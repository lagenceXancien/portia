<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Ai\Infrastructure\Services\xAi\Client;
use Ai\Infrastructure\Services\xAi\ImageService;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * #697: an image adapter's refusal of the request reached the person as
 * « An unexpected error occurred! » (500). POST /api/ai/images, through the
 * real ImagesApi and the real ExceptionMiddleware, now answers 422 with a
 * fixed, translated reason; a real fault stays a 500.
 */
final class ImagesApiAdapterRefusalTest extends TestCase
{
    /**
     * The real xAI adapter, on more reference images than it takes. Six is
     * past its limit on main (3) and after PR #664 (5).
     */
    public function testXaiOverItsReferenceLimitIsA422AndReservesNothing(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::never())->method('release');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $xai = $this->xai($api, $billing, $em, $model);

        $response = $this->post(
            fn(GenerateImageCommand $cmd) => $xai->generateImage(
                $cmd->workspace,
                $cmd->user,
                $cmd->model,
                $cmd->params,
            ),
            ['model' => $model->value, 'prompt' => 'a cat'],
            array_map(fn() => $this->png(), range(1, 6)),
        );

        $body = $this->refusal($response);
        self::assertMatchesRegularExpression(
            '/^This model accepts at most [35] reference images\.$/D',
            $body['message'],
        );
        self::assertStringNotContainsString('xAI', $body['message']);
    }

    /**
     * The refusals PR #664's Stability adapter throws (plain DomainException,
     * same text), and the other input refusals the image adapters throw on
     * main. Each one gets a fixed sentence, never the adapter's own text.
     *
     * @dataProvider refusals
     */
    public function testAnAdapterRefusalIsA422WithItsReason(
        \DomainException $thrown,
        string $reason,
    ): void {
        $response = $this->post(
            static fn() => throw $thrown,
            ['model' => 'sd-ultra', 'prompt' => 'a cat'],
        );

        $body = $this->refusal($response);
        self::assertSame($reason, $body['message']);
    }

    /** @return array<string,array{\DomainException,string}> */
    public static function refusals(): array
    {
        return [
            'SD Ultra asked to edit (Edit action, #664)' => [
                new DomainException('SD Ultra cannot edit an existing image; attach it as a reference instead.'),
                'This model can’t edit an existing image. Attach it as a reference instead.',
            ],
            'SD Ultra with two images (#664)' => [
                new DomainException('Stability AI accepts at most 1 reference image.'),
                'This model accepts only one reference image.',
            ],
            'strength out of range (#664)' => [
                new DomainException('The image strength must be between 0 and 1.'),
                'The image strength must be between 0 and 1.',
            ],
            'xAI on main, its limit in words' => [
                new DomainException('xAI accepts at most three reference images.'),
                'This model accepts at most 3 reference images.',
            ],
            'xAI after #664' => [
                new DomainException('xAI accepts at most 5 reference images.'),
                'This model accepts at most 5 reference images.',
            ],
            'a limit of two is not « only one »' => [
                new DomainException('Luma AI accepts at most 2 reference images.'),
                'This model accepts at most 2 reference images.',
            ],
            'no prompt (fal, xAI, OpenAI)' => [
                new DomainException('A prompt is required.'),
                'A prompt is required.',
            ],
            'no prompt (Stability, Clipdrop)' => [
                new DomainException('Missing parameter: prompt'),
                'A prompt is required.',
            ],
            'no prompt (Luma: the PHP DomainException)' => [
                new \DomainException('A prompt is required.'),
                'A prompt is required.',
            ],
            'fal: more images than the model makes' => [
                new DomainException('The number of images requested exceeds the model’s limits.'),
                'The number of images requested exceeds the model’s limits.',
            ],
            'retired model (AiServiceFactory)' => [
                new DomainException('This model has been retired. Choose an available model.'),
                'This model has been retired. Choose an available model.',
            ],
        ];
    }

    /**
     * DomainException is also how adapters report a provider answer they
     * cannot read: that is a fault, not the person's input.
     *
     * @dataProvider faults
     */
    public function testAnythingElseStaysA500WithoutItsText(\Throwable $thrown): void
    {
        $response = $this->post(
            static fn() => throw $thrown,
            ['model' => 'xai/grok-imagine-image', 'prompt' => 'a cat'],
        );

        self::assertSame(500, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('unexpected_error', $body['code']);
        self::assertStringNotContainsString(
            $thrown->getMessage(),
            (string) $response->getBody(),
        );
    }

    /** @return array<string,array{\Throwable}> */
    public static function faults(): array
    {
        return [
            'unreadable provider answer' => [new DomainException('xAI returned an invalid image URL.')],
            'unknown model' => [new DomainException('Unsupported model: secret-model-key')],
            'a limit sentence with something after it' => [
                new DomainException('xAI accepts at most 3 reference images. key=sk-123'),
            ],
            'a limit sentence with something before it' => [
                new DomainException('key=sk-123 xAI accepts at most 3 reference images.'),
            ],
            'a limit sentence behind a long provider text' => [
                new DomainException(
                    'The upstream gateway answered that its image model accepts at most 3 reference images.',
                ),
            ],
            'a limit sentence with a line after it' => [
                new DomainException("xAI accepts at most 3 reference images.\n"),
            ],
            'not a DomainException' => [new RuntimeException('boom at /var/www/src/x.php')],
        ];
    }

    /**
     * A provider error (`ApiException`, itself a DomainException) is still the
     * provider's 422, never read as the person's input, whatever its text.
     *
     * @dataProvider providerErrors
     */
    public function testAProviderErrorStaysAProviderError(string $text): void
    {
        $response = $this->post(
            static fn() => throw new \Ai\Domain\Exceptions\ApiException($text),
            ['model' => 'xai/grok-imagine-image', 'prompt' => 'a cat'],
        );

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('ai_provider_error', $body['code']);
        self::assertSame('The AI provider could not complete this request.', $body['message']);
    }

    /** @return array<string,array{string}> */
    public static function providerErrors(): array
    {
        return [
            'a provider fault' => ['Fal API key is not configured. Please contact your workspace owner.'],
            'a provider fault worded like a refusal' => ['A prompt is required.'],
        ];
    }

    /** @return array{code:string,message:string} */
    private function refusal(ResponseInterface $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('model_input_refused', $body['code']);
        self::assertArrayNotHasKey('correlation_id', $body);

        return $body;
    }

    /**
     * @param callable(GenerateImageCommand):mixed $dispatch
     * @param array<string,mixed> $payload
     * @param list<UploadedFile> $images
     */
    private function post(callable $dispatch, array $payload, array $images = []): ResponseInterface
    {
        $user = new UserEntity(
            new Email('refusal@example.test'),
            new FirstName('Refusal'),
            new LastName('Tester'),
        );
        $workspace = $user->getCurrentWorkspace();

        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback($dispatch);

        $handler = new ImagesApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->createStub(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );

        $request = (new ServerRequest(uri: 'https://app.test/api/ai/images', method: 'POST'))
            ->withAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
        if ($images !== []) {
            $request = $request->withUploadedFiles(['images' => $images]);
        }

        return (new ExceptionMiddleware(new UriFactory(), new NullLogger(), false))
            ->process($request, $handler);
    }

    private function xai(
        Client $api,
        BillingService $billing,
        EntityManagerInterface $em,
        Model $model,
    ): ImageService {
        $registry = (new ReflectionClass(ModelRegistry::class))->newInstanceWithoutConstructor();
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        $service = new ImageService(
            $api,
            new ProviderMediaFetcher(
                new PublicHttpFetcher(
                    new MockHttpClient(static fn(): never => throw new \LogicException('No fetch expected.')),
                    new WebResearchUrlGuard($resolver),
                ),
                true,
            ),
            new ProviderResponseReader(),
            $this->createMock(CostCalculator::class),
            $this->createMock(CdnInterface::class),
            $registry,
            $billing,
            $em,
        );
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$model->value => []]);

        return $service;
    }

    private function png(): UploadedFile
    {
        $bytes = (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );

        return new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            'reference.png',
            'image/png',
        );
    }
}
