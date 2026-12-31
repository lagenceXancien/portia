<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\CommandHandlers\ReadLibraryItemCommandHandler;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeImmutable;
use Easy\Container\Container;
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
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Title as PresetTitle;
use Preset\Domain\ValueObjects\Type as PresetType;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\MessageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Security\AccessSerializationContext;
use Psr\Http\Message\ResponseInterface;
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
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * A downloaded creation is named « Projet_titre_date_rang.ext » by the server,
 * for whoever may read it and nobody else.
 */
final class DownloadLibraryMediaTest extends TestCase
{
    private string $root;
    private UserEntity $owner;
    private UserEntity $member;
    private UserEntity $outsider;
    private WorkspaceEntity $workspace;
    private InMemoryLibraryItemRepository $repository;
    private DownloadLibraryFileRequestHandler $handler;
    private LibraryItemAccessControl $access;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/download-media-' . bin2hex(random_bytes(4));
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

        $storage = new PrivateStorage(new LocalFilesystemAdapter($this->root));
        // A creation is streamed: loading it whole is a failure of the route.
        $files = new class ($this->createMock(CdnInterface::class), $storage) extends FileService {
            public function getFileContents(AbstractFileEntity $file): string
            {
                throw new \LogicException('The file was loaded in memory.');
            }
        };
        $this->access = new LibraryItemAccessControl($dispatcher);
        $this->handler = new DownloadLibraryFileRequestHandler(
            $dispatcher,
            $this->access,
            $files,
            (new \ReflectionClass(\Presentation\Services\EditorAssetAccess::class))->newInstanceWithoutConstructor(),
        );
    }

    protected function tearDown(): void
    {
        AccessSerializationContext::clear();
        // Back to what the container gives without a binding.
        \Application::make(Container::class)->set(LibraryItemAccessControl::class);
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    private function store(string $key, string $content): string
    {
        file_put_contents($this->root . '/' . $key, $content);

        return $key;
    }

    private function video(string $title = 'Chien sur la plage', Visibility $visibility = Visibility::WORKSPACE): VideoEntity
    {
        $video = new VideoEntity($this->workspace, $this->owner, new Model('test-video-model'));
        $video->setTitle(new Title($title));
        $video->setVisibility($visibility);
        $video->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        $video->setOutputFile(new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($this->store('video-' . bin2hex(random_bytes(3)) . '.mp4', 'VIDEO-BYTES')),
            new Url('https://cdn.test/v.mp4'),
            new Size(11),
        ));
        $this->repository->add($video);

        return $video;
    }

    private function imageFile(string $content): ImageFileEntity
    {
        return new ImageFileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($this->store('img-' . bin2hex(random_bytes(3)) . '.png', $content)),
            new Url('https://cdn.test/i.png'),
            new Size(strlen($content)),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
    }

    /** @param list<string> $contents */
    private function image(array $contents, string $title = 'Affiche', Visibility $visibility = Visibility::WORKSPACE): ImageEntity
    {
        $image = new ImageEntity($this->workspace, $this->owner, new Model('test-image-model'));
        $image->setTitle(new Title($title));
        $image->setVisibility($visibility);
        $image->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        foreach ($contents as $index => $content) {
            $file = $this->imageFile($content);
            $file->addMeta('output_index', $index);
            $image->addOutputFile($file);
        }
        $this->repository->add($image);

        return $image;
    }

    private function get(string $type, string $itemId, string $fileId, UserEntity $user): ResponseInterface
    {
        $request = (new ServerRequest())
            ->withAttribute('type', $type)
            ->withAttribute('itemId', $itemId)
            ->withAttribute('fileId', $fileId)
            ->withAttribute(UserEntity::class, $user);

        return $this->handler->handle($request);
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

    public function testTheOwnerGetsTheVideoAsAnAttachmentUnderItsReadableName(): void
    {
        $video = $this->video();

        $response = $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->owner);

        self::assertSame(
            'attachment; filename="Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4"; '
            . "filename*=UTF-8''Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4",
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('11', $response->getHeaderLine('Content-Length'));
        self::assertSame('VIDEO-BYTES', (string) $response->getBody());
    }

    public function testAnAccentedNameKeepsItsAccentsInTheStarFormAndAnAsciiFallback(): void
    {
        $video = $this->video('Été à Noël');

        $header = $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->owner)
            ->getHeaderLine('Content-Disposition');

        self::assertSame(
            'attachment; filename="Mon-Espace_Ete-a-Noel_2026-11-11.mp4"; '
            . "filename*=UTF-8''Mon-Espace_%C3%89t%C3%A9-%C3%A0-No%C3%ABl_2026-11-11.mp4",
            $header,
        );
    }

    public function testEachImageOfABatchIsServedUnderItsOwnRank(): void
    {
        $image = $this->image(['ONE', 'TWO', 'THREE']);
        $files = $image->getOutputFiles();

        foreach ([1 => 'TWO', 2 => 'THREE'] as $index => $content) {
            $response = $this->get('images', (string) $image->getId(), (string) $files[$index]->getId(), $this->owner);

            self::assertStringContainsString(
                sprintf('filename="Mon-Espace_Affiche_2026-11-11_%d.png"', $index + 1),
                $response->getHeaderLine('Content-Disposition'),
            );
            self::assertSame($content, (string) $response->getBody());
        }
    }

    public function testASingleImageHasNoRank(): void
    {
        $image = $this->image(['ONE']);

        $response = $this->get('images', (string) $image->getId(), (string) $image->getOutputFile()->getId(), $this->owner);

        self::assertStringContainsString('filename="Mon-Espace_Affiche_2026-11-11.png"', $response->getHeaderLine('Content-Disposition'));
    }

    public function testAnImageIsNeverShownInlineWhateverItsBytes(): void
    {
        $image = $this->image(["RIFF\x10\x00\x00\x00WEBPVP8 "]);

        $response = $this->get('images', (string) $image->getId(), (string) $image->getOutputFile()->getId(), $this->owner);

        self::assertStringStartsWith('attachment;', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
    }

    public function testAWorkspaceMemberReadsAWorkspaceCreationAndGetsTheProjectName(): void
    {
        $video = $this->video();

        $response = $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->member);

        self::assertStringContainsString('filename="Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4"', $response->getHeaderLine('Content-Disposition'));
    }

    public function testAnotherWorkspaceIsRefusedForImagesAndVideos(): void
    {
        $video = $this->video();
        $image = $this->image(['ONE']);

        $this->assertNotFound(fn () => $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->outsider));
        $this->assertNotFound(fn () => $this->get('images', (string) $image->getId(), (string) $image->getOutputFile()->getId(), $this->outsider));
    }

    public function testAMemberCannotReadAnotherMembersPrivateCreation(): void
    {
        $video = $this->video('Brouillon', Visibility::PRIVATE);

        $this->assertNotFound(fn () => $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->member));
        // The owner still can.
        self::assertSame('VIDEO-BYTES', (string) $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->owner)->getBody());
    }

    public function testUnknownItemsWrongTypesAndForeignFilesAreNotFound(): void
    {
        $video = $this->video();
        $image = $this->image(['ONE', 'TWO']);
        $other = $this->video('Autre');
        $input = $this->imageFile('INPUT');
        $image->addInputFile($input);
        $cover = $this->imageFile('COVER');
        $video->setCoverImage($cover);
        $videoFile = (string) $video->getOutputFile()->getId();
        $unknown = '01a0f48e-d43c-7323-aa53-000000000000';

        // Unknown item, unknown file (an index out of range has no id to give).
        $this->assertNotFound(fn () => $this->get('videos', $unknown, $videoFile, $this->owner));
        $this->assertNotFound(fn () => $this->get('videos', (string) $video->getId(), $unknown, $this->owner));
        // An image is not a video, nor the other way round.
        $this->assertNotFound(fn () => $this->get('videos', (string) $image->getId(), (string) $image->getOutputFile()->getId(), $this->owner));
        $this->assertNotFound(fn () => $this->get('images', (string) $video->getId(), $videoFile, $this->owner));
        // Another item's file or cover, an input file: not a file of this creation
        // (its own cover is, #718).
        $this->assertNotFound(fn () => $this->get('videos', (string) $video->getId(), (string) $other->getOutputFile()->getId(), $this->owner));
        $this->assertNotFound(fn () => $this->get('images', (string) $image->getId(), (string) $input->getId(), $this->owner));
        $this->assertNotFound(fn () => $this->get('videos', (string) $other->getId(), (string) $cover->getId(), $this->owner));
        $this->assertNotFound(fn () => $this->get('images', (string) $image->getId(), (string) $other->getOutputFile()->getId(), $this->owner));
    }

    public function testTheResourcesCarryTheNameOfTheFileAndFollowARename(): void
    {
        $image = $this->image(['ONE', 'TWO', 'THREE', 'FOUR']);
        $video = $this->video();
        AccessSerializationContext::set($this->owner);

        $data = (new ImageResource($image))->jsonSerialize();
        self::assertSame('Mon-Espace_Affiche_2026-11-11_1.png', $data['download_name']);
        self::assertSame(
            ['_1.png', '_2.png', '_3.png', '_4.png'],
            array_map(
                static fn ($file) => substr($file->jsonSerialize()['download_name'], -6),
                $data['output_files'],
            ),
        );
        self::assertSame('Mon-Espace_Affiche_2026-11-11_1.png', $data['output_file']->jsonSerialize()['download_name']);
        self::assertSame('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);

        $image->setTitle(new Title('Nouvelle affiche'));
        $video->setTitle(new Title('Nouveau film'));

        self::assertSame('Mon-Espace_Nouvelle-affiche_2026-11-11_1.png', (new ImageResource($image))->jsonSerialize()['download_name']);
        self::assertSame('Mon-Espace_Nouveau-film_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);
    }

    /**
     * The download buttons follow `download_url` as given: it must be the route
     * for this item and this file, and that route must serve the file under the
     * very name the resource announces.
     */
    public function testEachOutputFileCarriesTheRouteThatServesItUnderItsName(): void
    {
        $image = $this->image(['ONE', 'TWO', 'THREE']);
        $video = $this->video();
        AccessSerializationContext::set($this->owner);

        $data = (new ImageResource($image))->jsonSerialize();
        $files = array_map(static fn ($file) => $file->jsonSerialize(), $data['output_files']);
        $files[] = $data['output_file']->jsonSerialize();
        $videoFile = (new VideoResource($video))->jsonSerialize()['output_file']->jsonSerialize();
        $files[] = $videoFile;

        self::assertSame(
            '/api/library/videos/' . $video->getId() . '/files/' . $video->getOutputFile()->getId() . '/content',
            $videoFile['download_url'],
        );
        self::assertSame('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4', $videoFile['download_name']);
        self::assertSame(
            '/api/library/images/' . $image->getId() . '/files/' . $image->getOutputFiles()[1]->getId() . '/content',
            $files[1]['download_url'],
        );

        foreach ($files as $file) {
            self::assertSame(
                1,
                preg_match('#^/api/library/(images|videos)/([0-9a-f-]{36})/files/([0-9a-f-]{36})/content$#', $file['download_url'], $route),
            );
            self::assertSame((string) $file['id'], $route[3]);

            $response = $this->get($route[1], $route[2], $route[3], $this->owner);

            self::assertStringContainsString(
                'filename="' . $file['download_name'] . '"',
                $response->getHeaderLine('Content-Disposition'),
            );
        }
        self::assertSame(['_1.png', '_2.png', '_3.png', '_1.png'], array_map(
            static fn (array $file) => substr($file['download_name'], -6),
            array_slice($files, 0, 4),
        ));
    }

    public function testAFileOutsideACreationHasNoDownloadRoute(): void
    {
        $image = $this->image(['ONE']);
        $image->addInputFile($this->imageFile('INPUT'));
        AccessSerializationContext::set($this->owner);

        // A cover has one since #718 (DownloadNamesRestTest); what a creation was made from has none.
        $inputs = json_decode((string) json_encode((new ImageResource($image))->jsonSerialize()['input_files']), true);

        self::assertStringNotContainsString('download_url', (string) json_encode($inputs));
    }

    /**
     * A conversation shared with the workspace shows what its author generated
     * in it, private creations included, and a reader of the conversation may
     * not fetch those from the route. That reader is not handed the route: the
     * button keeps the stored file, as before, instead of a link answering 404.
     */
    public function testAReaderWhoMayNotReadTheCreationIsNotHandedItsRoute(): void
    {
        $video = $this->video('Brouillon', Visibility::PRIVATE);
        $image = $this->image(['ONE', 'TWO'], 'Affiche', Visibility::PRIVATE);
        $conversation = Fixtures::conversation($this->workspace, $this->owner);
        $conversation->setVisibility(Visibility::WORKSPACE);
        $message = Fixtures::assistantMessage(
            $conversation,
            Fixtures::userMessage($conversation, $this->owner, 'Un chien et une affiche'),
        );
        $message->addLibraryItem($video);
        $message->addLibraryItem($image);
        // The resources ask the read check the route itself uses.
        \Application::make(Container::class)->set(LibraryItemAccessControl::class, $this->access);
        $files = static function () use ($message): array {
            $items = json_decode((string) json_encode(new MessageResource($message)), true)['items'];
            $files = [];
            foreach ($items as $item) {
                $files[] = $item['output_file'];
                foreach ($item['output_files'] ?? [] as $file) {
                    $files[] = $file;
                }
            }

            return $files;
        };

        // The route refuses this member.
        $this->assertNotFound(fn () => $this->get('videos', (string) $video->getId(), (string) $video->getOutputFile()->getId(), $this->member));
        AccessSerializationContext::set($this->member);
        $seen = $files();
        self::assertCount(4, $seen);
        foreach ($seen as $file) {
            self::assertArrayNotHasKey('download_url', $file);
        }

        // Their author still downloads them through it.
        AccessSerializationContext::set($this->owner);
        foreach ($files() as $file) {
            self::assertArrayHasKey('download_url', $file);
        }
    }

    public function testAResourceHasNoNameBeforeItHasAnOutputAndDoesNotNameTheWorkspaceToStrangers(): void
    {
        $empty = new ImageEntity($this->workspace, $this->owner, new Model('test-image-model'));
        $pending = new VideoEntity($this->workspace, $this->owner, new Model('test-video-model'));
        AccessSerializationContext::set($this->owner);

        self::assertNull((new ImageResource($empty))->jsonSerialize()['download_name']);
        self::assertSame([], (new ImageResource($empty))->jsonSerialize()['output_files']);
        self::assertNull((new VideoResource($pending))->jsonSerialize()['download_name']);

        $video = $this->video();
        AccessSerializationContext::set($this->outsider);
        self::assertSame('Chien-sur-la-plage_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);
        AccessSerializationContext::clear();
        self::assertSame('Chien-sur-la-plage_2026-11-11.mp4', (new VideoResource($video))->jsonSerialize()['download_name']);
    }

    public function testALockedTemplatesPromptIsNotInTheNameOfItsCreation(): void
    {
        $image = $this->image(['ONE'], '');
        $image->setRequestParams(RequestParams::fromArray(['prompt' => 'ULTRASECRETRECIPE glossy red']));
        $image->setPreset((new PresetEntity(PresetType::IMAGE_GENERATION, new PresetTitle('Secret')))->setLocked(true));
        AccessSerializationContext::set($this->owner);

        $json = json_encode((new ImageResource($image))->jsonSerialize());

        self::assertStringNotContainsString('ULTRASECRET', (string) $json);
        self::assertSame('Mon-Espace_image_2026-11-11.png', (new ImageResource($image))->jsonSerialize()['download_name']);
    }
}
