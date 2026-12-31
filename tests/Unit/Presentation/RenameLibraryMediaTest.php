<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\CommandHandlers\ReadLibraryItemCommandHandler;
use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use DateTimeImmutable;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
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
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;
use Presentation\RequestHandlers\Api\Library\UpdateItemRequestHandler;
use Presentation\Security\AccessSerializationContext;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * « Rename » on a creation (#449, point 6): the existing library update, run
 * for real, saves the title for whoever may edit the creation and nobody else,
 * and the next download is named after it.
 */
final class RenameLibraryMediaTest extends TestCase
{
    private string $root;
    private UserEntity $owner;
    private UserEntity $member;
    private UserEntity $outsider;
    private WorkspaceEntity $workspace;
    private InMemoryLibraryItemRepository $repository;
    private UpdateItemRequestHandler $update;
    private DownloadLibraryFileRequestHandler $download;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/rename-media-' . bin2hex(random_bytes(4));
        mkdir($this->root);

        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        $this->workspace->setName(new Name('Mon Espace'));
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Mia'), new LastName('Member'));
        $this->workspace->addUser($this->member);
        $this->member->setCurrentWorkspace($this->workspace);
        // Their own workspace, the current one.
        $this->outsider = new UserEntity(new Email('outsider@example.test'), new FirstName('Omar'), new LastName('Out'));

        $this->repository = new InMemoryLibraryItemRepository();
        $repository = $this->repository;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn ($command) => match (true) {
                $command instanceof ReadLibraryItemCommand => (new ReadLibraryItemCommandHandler($repository))->handle($command),
                $command instanceof UpdateLibraryItemCommand => (new UpdateLibraryItemCommandHandler($repository))->handle($command),
            }
        );

        $access = new LibraryItemAccessControl($dispatcher);
        $this->update = new UpdateItemRequestHandler(
            $access,
            new Validator(new Factory()),
            $dispatcher,
            (new ReflectionClass(LegacyContentMigrator::class))->newInstanceWithoutConstructor(),
            new ProviderMetadataPolicy(),
        );

        $storage = new PrivateStorage(new LocalFilesystemAdapter($this->root));
        $this->download = new DownloadLibraryFileRequestHandler(
            $dispatcher,
            $access,
            new FileService($this->createMock(CdnInterface::class), $storage),
            (new \ReflectionClass(\Presentation\Services\EditorAssetAccess::class))->newInstanceWithoutConstructor(),
        );
    }

    protected function tearDown(): void
    {
        AccessSerializationContext::clear();
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private function store(string $extension): ObjectKey
    {
        $key = 'media-' . bin2hex(random_bytes(3)) . '.' . $extension;
        file_put_contents($this->root . '/' . $key, 'BYTES');

        return new ObjectKey($key);
    }

    private function video(Visibility $visibility = Visibility::WORKSPACE): VideoEntity
    {
        $video = new VideoEntity($this->workspace, $this->owner, new Model('test-video-model'));
        $video->setTitle(new Title('Chien sur la plage'));
        $video->setVisibility($visibility);
        $video->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        $video->setOutputFile(new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            $this->store('mp4'),
            new Url('https://cdn.test/1d43335a.mp4'),
            new Size(5),
        ));
        $this->repository->add($video);

        return $video;
    }

    private function batch(int $count): ImageEntity
    {
        $image = new ImageEntity($this->workspace, $this->owner, new Model('test-image-model'));
        $image->setTitle(new Title('Affiche'));
        $image->setVisibility(Visibility::WORKSPACE);
        $image->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        for ($index = 0; $index < $count; $index++) {
            $file = new ImageFileEntity(
                new Storage(PrivateStorageInterface::LOOKUP_KEY),
                $this->store('png'),
                new Url('https://cdn.test/i.png'),
                new Size(5),
                new Width(1),
                new Height(1),
                new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
            );
            $file->addMeta('output_index', $index);
            $image->addOutputFile($file);
        }
        $this->repository->add($image);

        return $image;
    }

    /** The rename as the screens send it: POST /api/library/{id} { title }. */
    private function rename(AbstractLibraryItemEntity $item, mixed $title, UserEntity $user): array
    {
        // What UserMiddleware does for every API request.
        AccessSerializationContext::set($user);
        $request = (new ServerRequest([], [], '/api/library/' . $item->getId(), 'POST'))
            ->withParsedBody(['title' => $title])
            ->withAttribute('id', (string) $item->getId())
            ->withAttribute(UserEntity::class, $user);

        $response = $this->update->handle($request);
        self::assertSame(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function downloadName(string $type, AbstractLibraryItemEntity $item, AbstractFileEntity $file, UserEntity $user): string
    {
        $request = (new ServerRequest())
            ->withAttribute('type', $type)
            ->withAttribute('itemId', (string) $item->getId())
            ->withAttribute('fileId', (string) $file->getId())
            ->withAttribute(UserEntity::class, $user);
        $header = $this->download->handle($request)->getHeaderLine('Content-Disposition');
        self::assertSame(1, preg_match('/filename="([^"]+)"/', $header, $match), $header);

        return $match[1];
    }

    /** @param class-string<\Throwable> $class */
    private function assertRefused(string $class, callable $call, ?int $status = null): void
    {
        try {
            $call();
        } catch (\Throwable $th) {
            self::assertInstanceOf($class, $th);
            if ($status !== null) {
                self::assertSame($status, $th->getCode());
            }

            return;
        }
        self::fail($class . ' was expected.');
    }

    public function testTheOwnerRenamesAVideoAndItsNextDownloadIsNamedAfterTheNewTitle(): void
    {
        $video = $this->video();
        self::assertSame('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4', $this->downloadName('videos', $video, $video->getOutputFile(), $this->owner));

        $data = $this->rename($video, 'Chat au soleil', $this->owner);

        self::assertSame('Chat au soleil', $video->getTitle()->value);
        self::assertSame('Chat au soleil', $data['title']);
        // The screens take the new name from the answer, the route from the title.
        self::assertSame('Mon-Espace_Chat-au-soleil_2026-11-11.mp4', $data['download_name']);
        self::assertSame('Mon-Espace_Chat-au-soleil_2026-11-11.mp4', $data['output_file']['download_name']);
        self::assertSame('Mon-Espace_Chat-au-soleil_2026-11-11.mp4', $this->downloadName('videos', $video, $video->getOutputFile(), $this->owner));
    }

    public function testEachImageOfARenamedBatchKeepsItsRankUnderTheNewTitle(): void
    {
        $image = $this->batch(4);

        $data = $this->rename($image, 'Nouvelle affiche', $this->owner);

        self::assertSame(
            [
                'Mon-Espace_Nouvelle-affiche_2026-11-11_1.png',
                'Mon-Espace_Nouvelle-affiche_2026-11-11_2.png',
                'Mon-Espace_Nouvelle-affiche_2026-11-11_3.png',
                'Mon-Espace_Nouvelle-affiche_2026-11-11_4.png',
            ],
            array_column($data['output_files'], 'download_name'),
        );
        self::assertSame(
            'Mon-Espace_Nouvelle-affiche_2026-11-11_3.png',
            $this->downloadName('images', $image, $image->getOutputFiles()[2], $this->owner),
        );
    }

    public function testAMemberMayRenameACreationSharedWithTheWorkspace(): void
    {
        $video = $this->video(Visibility::WORKSPACE);

        $this->rename($video, 'Renommé par Mia', $this->member);

        self::assertSame('Renommé par Mia', $video->getTitle()->value);
    }

    public function testAMemberWhoMayOnlyReadACreationIsRefusedAndTheTitleStays(): void
    {
        // Published: every account reads it, only its author edits it.
        $video = $this->video(Visibility::PUBLIC);

        $this->assertRefused(HttpException::class, fn () => $this->rename($video, 'Volé', $this->member), 403);
        self::assertSame('Chien sur la plage', $video->getTitle()->value);
    }

    public function testAnotherMembersPrivateCreationIsNotFound(): void
    {
        $video = $this->video(Visibility::PRIVATE);

        $this->assertRefused(NotFoundException::class, fn () => $this->rename($video, 'Volé', $this->member));
        self::assertSame('Chien sur la plage', $video->getTitle()->value);
    }

    public function testSomeoneFromAnotherWorkspaceIsNotFoundEvenForABlankTitle(): void
    {
        $video = $this->video(Visibility::WORKSPACE);

        $this->assertRefused(NotFoundException::class, fn () => $this->rename($video, 'Volé', $this->outsider));
        // No validation answer that would tell them the creation exists.
        $this->assertRefused(NotFoundException::class, fn () => $this->rename($video, '  ', $this->outsider));
        self::assertSame('Chien sur la plage', $video->getTitle()->value);
    }

    public function testABlankTitleIsRefused(): void
    {
        $video = $this->video();

        foreach (['', '   ', "\t\n"] as $blank) {
            $this->assertRefused(ValidationException::class, fn () => $this->rename($video, $blank, $this->owner));
        }
        self::assertSame('Chien sur la plage', $video->getTitle()->value);
    }

    /** Spaces trim() does not know are still nothing to read (#449). */
    public function testATitleOfInvisibleUnicodeCharactersIsRefused(): void
    {
        $video = $this->video();

        $invisible = [
            'non-breaking spaces' => "\u{00A0}\u{00A0}",
            'a zero-width space' => "\u{200B}",
            'narrow no-break and ideographic spaces' => "\u{202F} \u{3000}",
            'a zero-width joiner and a byte order mark' => "\u{200D}\u{FEFF}",
        ];
        foreach ($invisible as $label => $blank) {
            try {
                $this->rename($video, $blank, $this->owner);
                self::fail("A title of {$label} was accepted.");
            } catch (ValidationException $e) {
                self::assertSame('title', $e->getParam(), $label);
            }
        }
        self::assertSame('Chien sur la plage', $video->getTitle()->value);
    }

    public function testATitleWithAnInnerNonBreakingSpaceIsKept(): void
    {
        $video = $this->video();

        $this->rename($video, "Chat\u{00A0}au soleil", $this->owner);

        self::assertSame("Chat\u{00A0}au soleil", $video->getTitle()->value);
    }

    public function testATitleLongerThan255CharactersIsRefusedAndOneOf255IsKept(): void
    {
        $video = $this->video();

        $this->assertRefused(ValidationException::class, fn () => $this->rename($video, str_repeat('a', 256), $this->owner));
        self::assertSame('Chien sur la plage', $video->getTitle()->value);

        $this->rename($video, str_repeat('é', 255), $this->owner);
        self::assertSame(str_repeat('é', 255), $video->getTitle()->value);
    }
}
