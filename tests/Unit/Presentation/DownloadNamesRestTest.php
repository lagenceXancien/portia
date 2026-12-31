<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\ConnectionGrants;
use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionArtifacts;
use AgentWork\Application\MissionDeliverableSharing;
use AgentWork\Application\MissionMembership;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Application\CommandHandlers\ReadLibraryItemCommandHandler;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Services\BatchRank;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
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
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\UserMiddleware;
use Presentation\RequestHandlers\Api\Library\DownloadLibraryFileRequestHandler;
use Presentation\Resources\Api\CompositionResource;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Security\AccessSerializationContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\Name;

/**
 * #718, the downloads #449 left out, on a real database and the real route:
 * a video (or a single image) of a Studio batch carries its rank, a cover is
 * served under the creation's name with « cover », an Agent's image or video
 * deliverable points at the route; nobody gets a file they may not read.
 */
final class DownloadNamesRestTest extends TestCase
{
    private string $root;
    private EntityManager $em;
    private UserEntity $owner;
    private UserEntity $member;
    private UserEntity $outsider;
    private WorkspaceEntity $workspace;
    private LibraryItemAccessControl $access;
    private DownloadLibraryFileRequestHandler $handler;
    private BatchRank $batches;
    /** The SQL sent to the database. */
    private AbstractLogger $queries;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/download-rest-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->em = $this->database();

        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        $this->workspace->setName(new Name('Mon Espace'));
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Mia'), new LastName('Member'));
        $this->workspace->addUser($this->member);
        $this->member->setCurrentWorkspace($this->workspace);
        $this->outsider = new UserEntity(new Email('outsider@example.test'), new FirstName('Omar'), new LastName('Out'));
        foreach ([$this->owner, $this->member, $this->outsider] as $user) {
            $this->em->persist($user);
        }
        $this->em->persist($this->workspace);
        $this->em->flush();

        $repository = new LibraryItemRepository($this->em);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn ($command) => (new ReadLibraryItemCommandHandler($repository))->handle($command)
        );
        $this->access = new LibraryItemAccessControl($dispatcher);
        $this->batches = new BatchRank($repository);
        $files = new FileService($this->createMock(CdnInterface::class), new PrivateStorage(new LocalFilesystemAdapter($this->root)));
        $this->handler = new DownloadLibraryFileRequestHandler(
            $dispatcher,
            $this->access,
            $files,
            (new \ReflectionClass(\Presentation\Services\EditorAssetAccess::class))->newInstanceWithoutConstructor(),
            batches: $this->batches,
        );

        // The resources ask the container, as in production.
        $container = \Application::make(Container::class);
        $container->set(BatchRank::class, $this->batches);
        $container->set(LibraryItemAccessControl::class, $this->access);
    }

    protected function tearDown(): void
    {
        AccessSerializationContext::clear();
        $container = \Application::make(Container::class);
        $container->set(BatchRank::class);
        $container->set(LibraryItemAccessControl::class);
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    // ---- point 1: the rank of a creation in its Studio batch ----------------

    public function testTheVideosOfABatchDownloadWithTheirRankInLaunchOrder(): void
    {
        // Launched in this order; a creation of the same second goes by its id (a UUIDv7).
        $first = $this->video('Chien', '08:00:00', 'batch-a');
        $second = $this->video('Chien', '08:00:05', 'batch-a');
        $third = $this->video('Chien', '08:00:05', 'batch-a');
        $alone = $this->video('Chien', '08:00:07');
        $this->em->flush();

        foreach ([1 => $first, 2 => $second, 3 => $third] as $rank => $video) {
            self::assertSame(
                sprintf('Mon-Espace_Chien_2026-11-11_%d.mp4', $rank),
                $this->filename('videos', $video, $video->getOutputFile(), $this->owner),
            );
            AccessSerializationContext::set($this->owner);
            self::assertSame(sprintf('Mon-Espace_Chien_2026-11-11_%d.mp4', $rank), $this->json(new VideoResource($video))['download_name']);
            self::assertSame(sprintf('Mon-Espace_Chien_2026-11-11_%d.mp4', $rank), $this->json(new VideoResource($video))['output_file']['download_name']);
        }
        self::assertSame('Mon-Espace_Chien_2026-11-11.mp4', $this->filename('videos', $alone, $alone->getOutputFile(), $this->owner));
        AccessSerializationContext::set($this->owner);
        self::assertSame('Mon-Espace_Chien_2026-11-11.mp4', $this->json(new VideoResource($alone))['download_name']);
    }

    public function testAReaderSeesTheSameRankAndOneLeftOnlyTheOnesStillThere(): void
    {
        $first = $this->video('Chien', '08:00:00', 'batch-a');
        $second = $this->video('Chien', '08:00:01', 'batch-a');
        $third = $this->video('Chien', '08:00:02', 'batch-a');
        $this->em->flush();

        // A workspace member reading the batch gets the author's ranks.
        self::assertSame('Mon-Espace_Chien_2026-11-11_3.mp4', $this->filename('videos', $third, $third->getOutputFile(), $this->member));

        // A creation of the batch put in the trash no longer takes a place.
        $this->em->find(VideoEntity::class, $second->getId())->trash($this->em->find(UserEntity::class, $this->owner->getId()));
        $this->em->flush();
        self::assertSame('Mon-Espace_Chien_2026-11-11_1.mp4', $this->filename('videos', $first, $first->getOutputFile(), $this->owner));
        self::assertSame('Mon-Espace_Chien_2026-11-11_2.mp4', $this->filename('videos', $third, $third->getOutputFile(), $this->owner));
    }

    public function testTheSameMarkElsewhereDoesNotCount(): void
    {
        [$stranger, $elsewhere] = $this->strangerWorkspace();
        // Another member's creation, another workspace's, and an image: none is of this batch.
        $this->video('Chien', '08:00:00', 'batch-a', $this->member);
        $foreign = new VideoEntity($elsewhere, $stranger, new Model('test-video-model'));
        $this->dress($foreign, 'Chien', '08:00:00', 'batch-a', $this->videoFile());
        $this->image(['ONE'], 'Chien', '08:00:00', 'batch-a');
        $mine = $this->video('Chien', '08:00:03', 'batch-a');
        $this->em->flush();

        self::assertSame('Mon-Espace_Chien_2026-11-11_1.mp4', $this->filename('videos', $mine, $mine->getOutputFile(), $this->owner));
        self::assertSame(1, $this->batches->of($foreign));
    }

    public function testAMarkThatOnlyLooksAlikeIsNotTheBatch(): void
    {
        // The database matches the mark as text; the rank compares it whole.
        $this->video('Chien', '08:00:00', 'batch-ab');
        $this->video('Chien', '08:00:01', 'xbatch-a');
        $this->video('Chien', '08:00:02', 'batch_a');
        $mine = $this->video('Chien', '08:00:03', 'batch-a');
        $this->em->flush();

        self::assertSame(1, $this->batches->of($mine));
    }

    public function testABatchIsFoundAmongManyMoreCreationsThanTheLookupReads(): void
    {
        // More than the 64 rows the lookup reads, stored first: the author's
        // other videos, and another workspace's videos that repeat the mark.
        [$stranger, $elsewhere] = $this->strangerWorkspace();
        for ($i = 0; $i < 70; $i++) {
            $this->video('Chien', '07:00:00');
            $foreign = new VideoEntity($elsewhere, $stranger, new Model('test-video-model'));
            $this->dress($foreign, 'Chien', '07:00:00', 'batch-a', $this->videoFile());
        }
        $this->video('Chien', '08:00:00', 'batch-a');
        $second = $this->video('Chien', '08:00:01', 'batch-a');
        $this->em->flush();

        $name = $this->filename('videos', $second, $second->getOutputFile(), $this->owner);
        self::assertSame('Mon-Espace_Chien_2026-11-11_2.mp4', $name);
    }

    public function testTheLookupReadsTheAuthorsCreationsOnly(): void
    {
        // Another member of the workspace repeats the mark more than the 64
        // rows the lookup reads, stored first: the database leaves them out.
        for ($i = 0; $i < 70; $i++) {
            $this->video('Chien', '07:00:00', 'batch-a', $this->member);
        }
        $this->video('Chien', '08:00:00', 'batch-a');
        $second = $this->video('Chien', '08:00:01', 'batch-a');
        $this->em->flush();

        self::assertSame(2, $this->batches->of($second));
    }

    public function testABatchIsReadOncePerRequestAndAfreshInTheNext(): void
    {
        $a = [$this->video('Chien', '08:00:00', 'batch-a'), $this->video('Chien', '08:00:01', 'batch-a'), $this->video('Chien', '08:00:02', 'batch-a')];
        $b = [$this->video('Chat', '08:00:03', 'batch-b'), $this->video('Chat', '08:00:04', 'batch-b')];
        // The same mark elsewhere is another lookup: another author, another type, another workspace.
        [, $elsewhere] = $this->strangerWorkspace();
        $elsewhere->addUser($this->owner);
        $mine = new VideoEntity($elsewhere, $this->owner, new Model('test-video-model'));
        $this->dress($mine, 'Chien', '08:00:05', 'batch-a', $this->videoFile());
        $others = [$this->video('Chien', '08:00:05', 'batch-a', $this->member), $this->image(['ONE'], 'Chien', '08:00:05', 'batch-a'), $mine];
        $this->em->flush();
        $middleware = new UserMiddleware($this->createStub(Dispatcher::class), batches: $this->batches);
        $ranks = fn (array $items): array => array_map(fn (AbstractLibraryItemEntity $item): ?int => $this->batches->of($item), $items);

        // A list of five videos from two batches: two lookups, the same ranks.
        self::assertSame([[1, 2, 3, 1, 2], 2], $this->inRequest($middleware, fn () => $ranks([...$a, ...$b])));
        self::assertSame([[1, 2, 3, 1, 2, 1, 1, 1], 5], $this->inRequest($middleware, fn () => $ranks([...$a, ...$b, ...$others])));

        // Outside a request (a cron run, a worker) every rank reads the database.
        $before = $this->batchReads();
        self::assertSame([1, 2, 3, 1, 2], $ranks([...$a, ...$b]));
        self::assertSame(5, $this->batchReads() - $before);

        // The next request reads afresh: a creation trashed in between leaves its place.
        $a[1]->trash($this->owner);
        $this->em->flush();
        self::assertSame([[1, 2, 1, 2], 2], $this->inRequest($middleware, fn () => $ranks([$a[0], $a[2], ...$b])));
    }

    public function testACreationAnsweredBeforeItIsStoredAlreadyHasItsRank(): void
    {
        // The answer to a generation request is written before the flush.
        $this->video('Chien', '08:00:00', 'batch-a');
        $this->em->flush();
        $fresh = new VideoEntity($this->workspace, $this->owner, new Model('test-video-model'));
        $this->dress($fresh, 'Chien', '08:00:00', 'batch-a', $this->videoFile(), false);

        AccessSerializationContext::set($this->owner);
        self::assertSame('Mon-Espace_Chien_2026-11-11_2.mp4', $this->json(new VideoResource($fresh))['download_name']);
    }

    public function testTheSingleImagesOfAStudioBatchAreRankedAsOneRequestsImagesAre(): void
    {
        $first = $this->image(['ONE'], 'Affiche', '08:00:00', 'batch-i');
        $second = $this->image(['TWO'], 'Affiche', '08:00:02', 'batch-i');
        $several = $this->image(['A', 'B'], 'Affiche', '08:00:04');
        $this->em->flush();

        self::assertSame('Mon-Espace_Affiche_2026-11-11_1.png', $this->filename('images', $first, $first->getOutputFile(), $this->owner));
        self::assertSame('Mon-Espace_Affiche_2026-11-11_2.png', $this->filename('images', $second, $second->getOutputFile(), $this->owner));
        AccessSerializationContext::set($this->owner);
        self::assertSame('Mon-Espace_Affiche_2026-11-11_2.png', $this->json(new ImageResource($second))['output_files'][0]['download_name']);
        // The images of one request keep their own ranks.
        self::assertSame('Mon-Espace_Affiche_2026-11-11_2.png', $this->filename('images', $several, $several->getOutputFiles()[1], $this->owner));
    }

    // ---- point 2: covers --------------------------------------------------

    public function testAVideoCoverIsServedUnderTheCreationsNameWithCover(): void
    {
        $video = $this->video('Chien', '08:00:00', 'batch-a');
        $cover = $this->imageFile('COVER');
        $video->setCoverImage($cover);
        $this->em->flush();

        $response = $this->get('videos', $video, $cover, $this->owner);
        self::assertStringContainsString('filename="Mon-Espace_Chien_2026-11-11_cover.png"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('COVER', (string) $response->getBody());

        AccessSerializationContext::set($this->owner);
        $data = $this->json(new VideoResource($video))['cover_image'];
        self::assertSame('Mon-Espace_Chien_2026-11-11_cover.png', $data['download_name']);
        self::assertSame('/api/library/videos/' . $video->getId() . '/files/' . $cover->getId() . '/content', $data['download_url']);
        // A workspace member reads it too.
        self::assertSame('Mon-Espace_Chien_2026-11-11_cover.png', $this->filename('videos', $video, $cover, $this->member));
    }

    public function testAMusicGivesItsCoverAndKeepsItsSound(): void
    {
        $cover = $this->imageFile('COVER');
        $sound = $this->videoFile('SOUND');
        $music = new CompositionEntity($this->workspace, $this->owner, new Model('test-music-model'), new Title('Berceuse'), new CompositionDetails(), $sound, $cover);
        $music->setVisibility(Visibility::WORKSPACE);
        $music->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));
        $this->em->persist($music);
        $video = $this->video('Chien', '08:00:01');
        $image = $this->image(['ONE'], 'Affiche', '08:00:02');
        $this->em->flush();

        AccessSerializationContext::set($this->owner);
        $data = $this->json(new CompositionResource($music));
        self::assertSame('/api/library/compositions/' . $music->getId() . '/files/' . $cover->getId() . '/content', $data['cover_image']['download_url']);
        self::assertSame('Mon-Espace_Berceuse_2026-11-11_cover.png', $data['cover_image']['download_name']);
        self::assertArrayNotHasKey('download_url', $data['output_file']);

        self::assertSame('Mon-Espace_Berceuse_2026-11-11_cover.png', $this->filename('compositions', $music, $cover, $this->owner));
        // The sound is not served by this rule, nor is the music under another type.
        $this->assertNotFound(fn () => $this->get('compositions', $music, $sound, $this->owner));
        $this->assertNotFound(fn () => $this->get('videos', $music, $cover, $this->owner));

        // The new type is a music's only: a video or an image is not served under it.
        $this->assertNotFound(fn () => $this->get('compositions', $video, $video->getOutputFile(), $this->owner));
        $this->assertNotFound(fn () => $this->get('compositions', $image, $image->getOutputFile(), $this->owner));
    }

    public function testACoverIsRefusedToWhoMayNotReadTheCreationAndUnderAnotherCreation(): void
    {
        $private = $this->video('Brouillon', '08:00:00', null, $this->owner, Visibility::PRIVATE);
        $cover = $this->imageFile('COVER');
        $private->setCoverImage($cover);
        $other = $this->video('Autre', '08:00:01');
        $music = new CompositionEntity($this->workspace, $this->owner, new Model('test-music-model'), new Title('Berceuse'), new CompositionDetails(), $this->videoFile('SOUND'), $this->imageFile('MUSIC-COVER'));
        $music->setVisibility(Visibility::PRIVATE);
        $this->em->persist($music);
        $this->em->flush();

        // Another member, another workspace: 404, and no route in what they are shown.
        $this->assertNotFound(fn () => $this->get('videos', $private, $cover, $this->member));
        $this->assertNotFound(fn () => $this->get('videos', $private, $cover, $this->outsider));
        $this->assertNotFound(fn () => $this->get('compositions', $music, $music->getCoverImage(), $this->member));
        $this->assertNotFound(fn () => $this->get('compositions', $music, $music->getCoverImage(), $this->outsider));
        AccessSerializationContext::set($this->member);
        self::assertArrayNotHasKey('download_url', $this->json(new VideoResource($private))['cover_image']);
        self::assertArrayNotHasKey('download_url', $this->json(new CompositionResource($music))['cover_image']);
        // A cover is served only under its own creation.
        $this->assertNotFound(fn () => $this->get('videos', $other, $cover, $this->owner));
    }

    // ---- point 2: an Agent's deliverables ---------------------------------

    public function testAnAgentsImageOrVideoDeliverablePointsAtTheRouteThatNamesIt(): void
    {
        $video = $this->video('Film de la mission', '08:00:00');
        $image = $this->image(['STORY'], 'Storyboard', '08:00:01');
        $this->em->flush();
        $deliverables = $this->deliverables();

        foreach ([[$video, 'video', 'videos', 'Mon-Espace_Film-de-la-mission_2026-11-11.mp4'], [$image, 'image', 'images', 'Mon-Espace_Storyboard_2026-11-11.png']] as [$item, $kind, $type, $name]) {
            $view = $deliverables->view($this->artifact($item, $kind), $this->member);
            $file = $item->getOutputFile();

            self::assertSame('/api/library/' . $type . '/' . $item->getId() . '/files/' . $file->getId() . '/content', $view['download_url']);
            // The stored file stays for watching; no name is handed out.
            self::assertSame('https://cdn.test/stored', $view['url']);
            self::assertArrayNotHasKey('download_name', $view);
            self::assertSame($name, $this->filename($type, $item, $file, $this->member));
        }
    }

    public function testADeliverableTheViewerMayNotReadGivesNoRoute(): void
    {
        $private = $this->video('Film prive', '08:00:00', null, $this->owner, Visibility::PRIVATE);
        $this->em->flush();
        $deliverables = $this->deliverables();

        foreach ([$this->member, $this->outsider] as $viewer) {
            $view = $deliverables->view($this->artifact($private, 'video'), $viewer);
            self::assertSame('restricted', $view['status']);
            self::assertArrayNotHasKey('download_url', $view);
            self::assertArrayNotHasKey('url', $view);
        }
        // Its author has it.
        self::assertArrayHasKey('download_url', $deliverables->view($this->artifact($private, 'video'), $this->owner));
    }

    // ---- helpers ----------------------------------------------------------

    private function deliverables(): MissionDeliverableSharing
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new MissionStore($db);
        $membership = new MissionMembership($this->em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($this->em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $this->em, $membership));
        $artifacts = new MissionArtifacts($store, $access, $this->em, $this->createMock(PrivateStorageInterface::class), new AgentsClient(new MockHttpClient(), 'test'));

        return new MissionDeliverableSharing($store, $access, $this->em, $this->access, $artifacts);
    }

    /** A deliverable row as MissionArtifacts::capture() stores it for a Library take. */
    private function artifact(AbstractLibraryItemEntity $item, string $kind): array
    {
        return ['id' => 'artifact-1', 'parent_id' => 'mission-1', 'status' => 'done', 'payload' => [
            'path' => '/workspace/out/take.' . ($kind === 'video' ? 'mp4' : 'png'),
            'library_item_id' => (string) $item->getId(), 'kind' => $kind, 'url' => 'https://cdn.test/stored',
        ]];
    }

    private function filename(string $type, AbstractLibraryItemEntity $item, AbstractFileEntity $file, UserEntity $user): string
    {
        $header = $this->get($type, $item, $file, $user)->getHeaderLine('Content-Disposition');
        self::assertSame(1, preg_match('/filename="([^"]+)"/', $header, $match), $header);

        return $match[1];
    }

    private function get(string $type, AbstractLibraryItemEntity $item, AbstractFileEntity $file, UserEntity $user): ResponseInterface
    {
        // Each request reads the database afresh, as a new request would.
        $this->em->clear();
        $request = (new ServerRequest())
            ->withAttribute('type', $type)
            ->withAttribute('itemId', (string) $item->getId())
            ->withAttribute('fileId', (string) $file->getId())
            ->withAttribute(UserEntity::class, $this->em->find(UserEntity::class, $user->getId()));

        return $this->handler->handle($request);
    }

    /** @return array{mixed, int} What the work gives, and how many batch lookups it made, within one request. */
    private function inRequest(UserMiddleware $middleware, callable $work): array
    {
        $before = $this->batchReads();
        $handler = new class ($work) implements RequestHandlerInterface {
            public mixed $result = null;

            /** @param callable $work */
            public function __construct(private $work)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->result = ($this->work)();

                return new Response();
            }
        };
        $middleware->process(new ServerRequest(), $handler);

        return [$handler->result, $this->batchReads() - $before];
    }

    private function batchReads(): int
    {
        return count(array_filter($this->queries->sql, static fn (string $sql): bool => (bool) preg_match('/request_params LIKE/i', $sql)));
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

    private function json(object $resource): array
    {
        return json_decode((string) json_encode($resource), true);
    }

    private function video(string $title, string $time, ?string $mark = null, ?UserEntity $user = null, Visibility $visibility = Visibility::WORKSPACE): VideoEntity
    {
        $video = new VideoEntity($this->workspace, $user ?? $this->owner, new Model('test-video-model'));
        $this->dress($video, $title, $time, $mark, $this->videoFile(), true, $visibility);

        return $video;
    }

    /** @param list<string> $contents */
    private function image(array $contents, string $title, string $time, ?string $mark = null): ImageEntity
    {
        $image = new ImageEntity($this->workspace, $this->owner, new Model('test-image-model'));
        foreach ($contents as $index => $content) {
            $file = $this->imageFile($content);
            $file->addMeta('output_index', $index);
            $image->addOutputFile($file);
        }
        $this->dress($image, $title, $time, $mark, null);

        return $image;
    }

    private function dress(
        AbstractLibraryItemEntity $item,
        string $title,
        string $time,
        ?string $mark,
        ?FileEntity $output,
        bool $persist = true,
        Visibility $visibility = Visibility::WORKSPACE,
    ): void {
        $item->setTitle(new Title($title));
        $item->setVisibility($visibility);
        $item->setOriginalDates(new DateTimeImmutable('2026-11-11 ' . $time));
        $item->setRequestParams(RequestParams::fromArray(['prompt' => 'Un chien'] + ($mark !== null ? ['batch' => $mark] : [])));
        if ($item instanceof VideoEntity && $output !== null) {
            $item->setOutputFile($output);
        }
        if ($persist) {
            $this->em->persist($item);
        }
    }

    private function videoFile(string $content = 'VIDEO-BYTES'): FileEntity
    {
        return new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($this->store('video-' . bin2hex(random_bytes(4)) . '.mp4', $content)),
            new Url('https://cdn.test/v.mp4'),
            new Size(strlen($content)),
        );
    }

    private function imageFile(string $content): ImageFileEntity
    {
        return new ImageFileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($this->store('img-' . bin2hex(random_bytes(4)) . '.png', $content)),
            new Url('https://cdn.test/i.png'),
            new Size(strlen($content)),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
    }

    private function store(string $key, string $content): string
    {
        file_put_contents($this->root . '/' . $key, $content);

        return $key;
    }

    /** @return array{UserEntity, WorkspaceEntity} */
    private function strangerWorkspace(): array
    {
        $stranger = new UserEntity(new Email('stranger@example.test'), new FirstName('Sam'), new LastName('Stranger'));
        $this->em->persist($stranger);
        $this->em->persist($stranger->getCurrentWorkspace());

        return [$stranger, $stranger->getCurrentWorkspace()];
    }

    private function database(): EntityManager
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $this->queries = new class extends AbstractLogger {
            /** @var list<string> */
            public array $sql = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->sql[] = (string) $context['sql'];
                }
            }
        };
        $config->setMiddlewares([new LoggingMiddleware($this->queries)]);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return $em;
    }
}
