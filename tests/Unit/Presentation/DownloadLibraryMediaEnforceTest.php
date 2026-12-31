<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Application\CommandHandlers\ReadLibraryItemCommandHandler;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeImmutable;
use Easy\Container\Container;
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
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Security\AccessSerializationContext;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * The image and video download route under the enforced access model, and the
 * name it gives: a work folder is only named to who may open it.
 */
final class DownloadLibraryMediaEnforceTest extends TestCase
{
    private ?string $previousMode = null;
    private string $root;
    private UserEntity $owner;
    private UserEntity $member;
    private UserEntity $outsider;
    private WorkspaceEntity $workspace;
    private InMemoryLibraryItemRepository $repository;
    /** @var array<string, list<ResourceAccessGrantEntity>> */
    private array $grants = [];
    private AccessDecisionService $decisions;
    private DownloadLibraryFileRequestHandler $handler;

    protected function setUp(): void
    {
        $this->previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';

        $this->root = sys_get_temp_dir() . '/download-media-enforce-' . bin2hex(random_bytes(4));
        mkdir($this->root);

        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        $this->workspace->setName(new Name('Mon Espace'));
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Mia'), new LastName('Member'));
        $this->workspace->addUser($this->member);
        $this->member->setCurrentWorkspace($this->workspace);
        $this->outsider = new UserEntity(new Email('outsider@example.test'), new FirstName('Omar'), new LastName('Out'));

        $this->repository = new InMemoryLibraryItemRepository();
        $repository = $this->repository;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn ($command) => (new ReadLibraryItemCommandHandler($repository))->handle($command)
        );

        $grants = $this->createStub(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturnCallback(
            fn (ResourceType $type, Id $id): array => $this->grants[(string) $id] ?? []
        );
        $this->decisions = new AccessDecisionService($grants, new AccessResourceDescriptorFactory());
        $folders = new WorkFolderAccessControl($this->decisions);
        \Application::make(Container::class)->set(WorkFolderAccessControl::class, $folders);

        $this->handler = new DownloadLibraryFileRequestHandler(
            $dispatcher,
            new LibraryItemAccessControl($dispatcher, new LibraryItemReadPolicy(), $this->decisions),
            new FileService($this->createMock(CdnInterface::class), new PrivateStorage(new LocalFilesystemAdapter($this->root))),
            (new \ReflectionClass(\Presentation\Services\EditorAssetAccess::class))->newInstanceWithoutConstructor(),
            folders: $folders,
        );
    }

    protected function tearDown(): void
    {
        AccessSerializationContext::clear();
        \Application::make(Container::class)->set(WorkFolderAccessControl::class, new WorkFolderAccessControl());
        if ($this->previousMode === null) {
            unset($_ENV['ACCESS_POLICY_MODE']);
        } else {
            $_ENV['ACCESS_POLICY_MODE'] = $this->previousMode;
        }
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private function grant(object $resource, ResourceType $type, PrincipalType $principal, Id $principalId): void
    {
        $this->grants[(string) $resource->getId()][] = new ResourceAccessGrantEntity(
            $this->workspace,
            $type,
            $resource->getId(),
            $principal,
            $principalId,
            AccessRole::VIEWER,
        );
    }

    private function shareWithWorkspace(object $item): void
    {
        $this->grant($item, ResourceType::LIBRARY_ITEM, PrincipalType::WORKSPACE, $this->workspace->getId());
    }

    private function video(string $title = 'Chien sur la plage', ?WorkFolderEntity $folder = null): VideoEntity
    {
        $key = 'video-' . bin2hex(random_bytes(3)) . '.mp4';
        file_put_contents($this->root . '/' . $key, 'VIDEO-BYTES');
        $video = new VideoEntity($this->workspace, $this->owner, new Model('test-video-model'));
        $video->setTitle(new Title($title));
        $video->setVisibility(Visibility::PRIVATE);
        $video->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        $video->setWorkFolder($folder);
        $video->setOutputFile(new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($key),
            new Url('https://cdn.test/v.mp4'),
            new Size(11),
        ));
        $this->repository->add($video);

        return $video;
    }

    private function image(?WorkFolderEntity $folder = null): ImageEntity
    {
        $key = 'img-' . bin2hex(random_bytes(3)) . '.png';
        file_put_contents($this->root . '/' . $key, 'PNG');
        $image = new ImageEntity($this->workspace, $this->owner, new Model('test-image-model'));
        $image->setTitle(new Title('Affiche'));
        $image->setVisibility(Visibility::PRIVATE);
        $image->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        $image->setWorkFolder($folder);
        $image->addOutputFile(new ImageFileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($key),
            new Url('https://cdn.test/i.png'),
            new Size(3),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $this->repository->add($image);

        return $image;
    }

    private function get(string $type, object $item, UserEntity $user, ?string $fileId = null): ResponseInterface
    {
        $file = $item instanceof ImageEntity ? $item->getOutputFile() : $item->getOutputFile();

        return $this->handler->handle((new ServerRequest())
            ->withAttribute('type', $type)
            ->withAttribute('itemId', (string) $item->getId())
            ->withAttribute('fileId', $fileId ?? (string) $file->getId())
            ->withAttribute(UserEntity::class, $user));
    }

    private function assertNotFound(callable $call): void
    {
        try {
            $call();
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('A NotFoundException was expected.');
    }

    private function secretFolder(): WorkFolderEntity
    {
        // The owner's project, shared with nobody and reserved: its name is not the member's to see.
        return (new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Rachat Concurrent', $this->owner))
            ->restrict(true);
    }

    public function testEnforcedReadsFollowTheGrants(): void
    {
        $shared = $this->video();
        $this->shareWithWorkspace($shared);
        $private = $this->video('Brouillon');
        $trashed = $this->video('Jeté');
        $this->shareWithWorkspace($trashed);
        $trashed->trash($this->owner);

        self::assertSame('VIDEO-BYTES', (string) $this->get('videos', $shared, $this->member)->getBody());
        self::assertSame('VIDEO-BYTES', (string) $this->get('videos', $private, $this->owner)->getBody());
        $this->assertNotFound(fn () => $this->get('videos', $private, $this->member));
        $this->assertNotFound(fn () => $this->get('videos', $shared, $this->outsider));
        $this->assertNotFound(fn () => $this->get('videos', $trashed, $this->member));

        // Removed from the workspace: the grant to the workspace no longer reaches them.
        $this->workspace->removeUser($this->member);
        $this->assertNotFound(fn () => $this->get('videos', $shared, $this->member));
    }

    public function testAMemberSharedOneCreationDoesNotLearnTheNameOfAFolderTheyCannotOpen(): void
    {
        $folder = $this->secretFolder();
        $video = $this->video('Chien', $folder);
        $image = $this->image($folder);
        $this->grant($video, ResourceType::LIBRARY_ITEM, PrincipalType::USER, $this->member->getId());
        $this->grant($image, ResourceType::LIBRARY_ITEM, PrincipalType::USER, $this->member->getId());

        $header = $this->get('videos', $video, $this->member)->getHeaderLine('Content-Disposition');
        self::assertStringContainsString('filename="Mon-Espace_Chien_2026-11-11.mp4"', $header);
        self::assertStringNotContainsString('Rachat', $header);

        AccessSerializationContext::set($this->member);
        self::assertSame('Mon-Espace_Chien_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);
        self::assertStringNotContainsString('Rachat', (string) json_encode((new ImageResource($image))->jsonSerialize()));

        // Its owner opens the folder, so its name is theirs.
        self::assertStringContainsString(
            'filename="Rachat-Concurrent_Chien_2026-11-11.mp4"',
            $this->get('videos', $video, $this->owner)->getHeaderLine('Content-Disposition'),
        );
        AccessSerializationContext::set($this->owner);
        self::assertSame('Rachat-Concurrent_Affiche_2026-11-11.png', (new ImageResource($image))->jsonSerialize()['download_name']);
    }

    public function testAViewerWithoutACurrentWorkspaceGetsANameNotAnError(): void
    {
        $video = $this->video();
        $image = $this->image();
        $homeless = new UserEntity(new Email('homeless@example.test'), new FirstName('Ho'), new LastName('Me'));
        // What onDelete: SET NULL leaves to an account that owns no workspace.
        (new \ReflectionProperty(UserEntity::class, 'currentWorkspace'))->setValue($homeless, null);
        AccessSerializationContext::set($homeless);

        self::assertSame('Chien-sur-la-plage_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);
        self::assertSame('Affiche_2026-11-11.png', (new ImageResource($image))->jsonSerialize()['download_name']);
    }
}
