<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #443, the screen and the server together: the requests of
 * tests/Fixtures/video-frame-roles-requests.json are the ones the mounted Video Studio writes
 * (tests/js/reference-role-menu.test.js asserts it, field for field). Each one goes here through the
 * real VideoApi, then the real VideoService with the real card of Seedance 2.5: none is refused, and
 * each image reaches the provider in the place its card showed -- start, end or reference.
 *
 * Doubles: the dispatcher (it hands over the command), fal's client and the workspace.
 */
final class VideoFrameRolesClientContractTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';

    /**
     * @dataProvider requestsOfTheScreen
     *
     * @param list<string> $cards
     * @param list<array{0:string,1:string}> $fields
     * @param array<string,string|list<string>> $provider
     */
    public function testARequestWrittenByTheScreenIsAcceptedAndPlacesEachImageAsItsCardSaid(
        string $prompt,
        array $cards,
        array $fields,
        string $endpoint,
        array $provider,
    ): void {
        $command = $this->post($prompt, $fields);

        [$sentTo, $body] = $this->generate($command->params);

        self::assertSame($endpoint, $sentTo);

        foreach (['image_url', 'end_image_url', 'image_urls'] as $field) {
            if (!array_key_exists($field, $provider)) {
                self::assertArrayNotHasKey($field, $body, "The provider must not get « $field ».");

                continue;
            }

            $expected = is_array($provider[$field])
                ? array_map(static fn (string $name): string => self::url($name), $provider[$field])
                : self::url($provider[$field]);
            self::assertSame($expected, $body[$field]);
        }

        // What the cards said is what the provider got: no card says « Start » for an image sent elsewhere.
        self::assertSame(in_array('Start', $cards, true), isset($body['image_url']));
        self::assertSame(in_array('End', $cards, true), isset($body['end_image_url']));
    }

    public static function requestsOfTheScreen(): iterable
    {
        $cases = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/video-frame-roles-requests.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        foreach ($cases as $case) {
            yield $case['name'] => [$case['prompt'], $case['cards'], $case['fields'], $case['endpoint'], $case['provider']];
        }
    }

    public function testTheFixtureCoversChosenAndDeducedRoles(): void
    {
        $withRoles = 0;
        $without = 0;
        foreach (self::requestsOfTheScreen() as $case) {
            in_array('frame_roles[]', array_column($case[2], 0), true) ? $withRoles++ : $without++;
        }

        self::assertGreaterThanOrEqual(5, $withRoles);
        self::assertGreaterThanOrEqual(3, $without);
    }

    /**
     * The form as PHP reads it: `name[]` fields become lists, the files of `frames[]` are uploads.
     *
     * @param list<array{0:string,1:string}> $fields
     */
    private function post(string $prompt, array $fields): GenerateVideoCommand
    {
        $query = [];
        $files = [];
        foreach ($fields as [$field, $value]) {
            if ($field === 'frames[]') {
                $bytes = self::png($value);
                $files[] = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, $value, 'image/png');

                continue;
            }

            $query[] = rawurlencode($field) . '=' . rawurlencode($value);
        }
        $query[] = 'model=' . rawurlencode(self::MODEL);
        $query[] = 'prompt=' . rawurlencode($prompt);
        parse_str(implode('&', $query), $parsed);

        $user = new UserEntity(new Email('roles@example.test'), new FirstName('Image'), new LastName('Roles'));
        $captured = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (GenerateVideoCommand $command) use (&$captured): bool {
                $captured = $command;

                return true;
            }))
            ->willReturn(new VideoEntity($user->getCurrentWorkspace(), $user, new Model(self::MODEL)));

        $validator = $this->createMock(Validator::class);
        $validator->method('validateRequest');

        $api = new VideoApi(
            $validator,
            $dispatcher,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createMock(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );

        $api->handle(
            (new ServerRequest())
                ->withAttribute(UserEntity::class, $user)
                ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
                ->withUploadedFiles($files === [] ? [] : ['frames' => $files])
                ->withParsedBody($parsed)
        );

        self::assertInstanceOf(GenerateVideoCommand::class, $captured);
        self::assertSame(self::MODEL, $captured->model->value);

        return $captured;
    }

    /**
     * @param array<string,mixed> $params what the command carries to the service
     *
     * @return array{0:string,1:array<string,mixed>} the provider's endpoint and the body it received
     */
    private function generate(array $params): array
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->method('allocate')->willReturnCallback(static fn (CreditCount $credit) => $workspace);

        $sent = [];
        $client = $this->createMock(FalAiClient::class);
        // An upload is named after the picture it carries, so the body says which image went where.
        $client->method('uploadFileToCdn')->willReturnCallback(static function (string $contents): string {
            foreach (['a.png', 'b.png', 'c.png'] as $name) {
                if ($contents === self::png($name)) {
                    return self::url($name);
                }
            }

            self::fail('An upload that is none of the images of the request.');
        });
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (string $method, string $endpoint, array $body) use (&$sent): Response {
                $sent = [$endpoint, $body];
                $response = new Response();
                $response->getBody()->write((string) json_encode(['request_id' => 'r1', 'response_url' => 'https://queue.fal.run/r1']));
                $response->getBody()->rewind();

                return $response;
            }
        );

        $registry = $this->registry();
        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            new CostCalculator($registry, [self::MODEL => 23.54]),
            $registry,
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );

        $service->generateVideo($workspace, $this->createMock(UserEntity::class), new Model(self::MODEL), $params);

        return [$sent[0], $sent[1]];
    }

    private static function url(string $name): string
    {
        return 'https://cdn.test/' . $name;
    }

    /** A real picture for each name, each of its own width, so one is told from another by its bytes. */
    private static function png(string $name): string
    {
        static $made = [];

        if (!isset($made[$name])) {
            $image = imagecreatetruecolor(8 + ord($name[0]) - ord('a'), 8);
            ob_start();
            imagepng($image);
            $made[$name] = (string) ob_get_clean();
        }

        return $made[$name];
    }

    private function registry(): ModelRegistry
    {
        $directory = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        )['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'directory' ? $directory : null);

        return $registry;
    }
}
