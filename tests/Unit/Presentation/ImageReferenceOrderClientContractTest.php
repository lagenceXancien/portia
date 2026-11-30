<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Image Studio, issue #447: the request the page writes for a list that mixes
 * Library picks and files, given to the real ImagesApi. The cases are the ones
 * tests/js/reference-single-list.test.js plays on the real page, where it
 * checks that the page writes exactly `body`; here the same `body` goes in as
 * PHP reads a multipart form (a field `name[]` is the list `name`), and the
 * command handed to the dispatcher must hold the references in `model_gets`.
 */
final class ImageReferenceOrderClientContractTest extends TestCase
{
    private const CASES = __DIR__ . '/../../Fixtures/image-reference-order-cases.json';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA'
        . '60e6kgAAAABJRU5ErkJggg==';

    private WorkspaceEntity $workspace;
    private UserEntity $user;

    /** @var array<string, ImageEntity> */
    private array $library = [];

    /** @var array<string, string> object key => label written in the file */
    private array $contents = [];

    private FileService&MockObject $files;

    protected function setUp(): void
    {
        $this->user = $this->user('order-owner@example.test');
        $this->workspace = $this->user->getCurrentWorkspace();
        $this->files = $this->createMock(FileService::class);
        $this->files->method('getFileContents')->willReturnCallback(
            fn(ImageFileEntity $file): string => base64_decode(self::PNG)
                . $this->contents[$file->getObjectKey()->value]
        );
    }

    /**
     * @dataProvider cases
     * @param list<array{string, string}> $body
     * @param array<string, list<string>> $modelGets
     */
    public function testTheModelGetsTheReferencesInTheOrderThePageShows(array $body, array $modelGets): void
    {
        $payload = [];
        $uploads = [];

        foreach ($body as [$field, $value]) {
            self::assertStringEndsWith('[]', $field, 'every reference field of the page is a list');
            $name = substr($field, 0, -2);

            if ($name === 'images' || str_starts_with($name, 'media_')) {
                $uploads[$name][] = $this->upload($value);
                continue;
            }

            $payload[$name][] = $name === 'source_image_ids' ? $this->libraryImage($value) : $value;
        }

        $cmd = $this->generate($payload, $uploads);

        $got = [];
        foreach ($cmd->params as $key => $value) {
            if ($key === 'images' || str_starts_with($key, 'media_')) {
                $got[$key] = $this->labels($value);
            }
        }

        ksort($got);
        ksort($modelGets);
        self::assertSame($modelGets, $got);
    }

    /** @return iterable<string, array{list<array{string, string}>, array<string, list<string>>}> */
    public static function cases(): iterable
    {
        $fixture = json_decode((string) file_get_contents(self::CASES), true, 512, JSON_THROW_ON_ERROR);

        foreach ($fixture['cases'] as $case) {
            yield $case['name'] => [$case['body'], $case['model_gets']];
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<UploadedFileInterface>> $uploads
     */
    private function generate(array $payload, array $uploads = []): GenerateImageCommand
    {
        $sent = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function (object $cmd) use (&$sent): never {
                $sent[] = $cmd;
                throw new \OutOfRangeException('stop after dispatch');
            }
        );

        try {
            $this->handler($dispatcher)->handle($this->request(['model' => 'target-image'] + $payload, $uploads));
        } catch (\OutOfRangeException) {
        }

        self::assertCount(1, $sent, 'the command reaches the dispatcher');

        return $sent[0];
    }

    private function handler(Dispatcher $dispatcher): ImagesApi
    {
        $validator = $this->createStub(Validator::class);
        $repo = $this->createStub(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturnCallback(
            fn(Id $id): ImageEntity => $this->library[(string) $id] ?? throw new LibraryItemNotFoundException($id)
        );

        return new ImagesApi(
            $validator,
            $dispatcher,
            $repo,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );
    }

    /** @param array<string, list<UploadedFileInterface>> $uploads */
    private function request(array $payload, array $uploads = []): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $this->workspace)
            ->withAttribute(UserEntity::class, $this->user)
            ->withParsedBody($payload)
            ->withUploadedFiles($uploads);
    }

    /** A library image whose file carries $label; returns its id. */
    private function libraryImage(
        string $label,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $owner = null,
        Visibility $visibility = Visibility::PRIVATE,
    ): string {
        $item = new ImageEntity(
            $workspace ?? $this->workspace,
            $owner ?? $this->user,
            new Model('source-image'),
            visibility: $visibility,
        );
        $key = 'ws/' . $label . '.png';
        $this->contents[$key] = $label;
        $item->setOutputFile(new ImageFileEntity(
            new Storage('external'),
            new ObjectKey($key),
            new Url('https://cdn.test/' . $label . '.png'),
            new Size(100),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $this->library[(string) $item->getId()] = $item;

        return (string) $item->getId();
    }

    private function upload(string $label): UploadedFileInterface
    {
        $bytes = base64_decode(self::PNG) . $label;

        return (new UploadedFileFactory())->createUploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            $label . '.png',
            'image/png',
        );
    }

    /**
     * @param list<UploadedFileInterface> $files
     * @return list<string> the label each file carries, in the order the model gets them
     */
    private function labels(array $files): array
    {
        $prefix = strlen(base64_decode(self::PNG));

        return array_map(
            static fn(UploadedFileInterface $file): string => substr((string) $file->getStream(), $prefix),
            $files
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Order'), new LastName('Tester'));
    }
}
