<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Access\Infrastructure\Repositories\DoctrineOrm\ResourceAccessGrantRepository;
use Ai\Application\CommandHandlers\ListLibraryItemsCommandHandler;
use Ai\Application\Commands\ListLibraryItemsCommand;
use Ai\Application\Services\LibraryItemFavorites;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemFavoriteRepositoryInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemFavoriteRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Application;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use Easy\Http\Message\RequestMethod;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Library\FavoriteItemRequestHandler;
use Presentation\RequestHandlers\Api\Library\ListItemsRequestHandler;
use Presentation\Resources\Api\FavoritesPreload;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Security\AccessSerializationContext;
use Psr\Log\AbstractLogger;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The personal favorite of the Image and Video Studios (#451), against a real
 * SQLite schema: the stars of one member are theirs alone, only what they can
 * read here is starred or listed, and a page costs one query for its stars.
 */
final class LibraryItemFavoritesTest extends TestCase
{
    private EntityManagerInterface $em;
    private Container $container;
    private QueryLog $queries;
    private ?string $previousMode = null;
    private static ?\Doctrine\ORM\Configuration $config = null;
    private static ?QueryLog $log = null;
    /** @var list<string>|null */
    private static ?array $schema = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousMode = $_ENV['ACCESS_POLICY_MODE'] ?? null;
        $this->queries = new QueryLog();

        $registry = Type::getTypeRegistry();
        if (!$registry->has('uuid_binary')) {
            $registry->register('uuid_binary', new UuidBinaryType());
        }

        // One configuration for the whole class: its metadata cache is what takes the time.
        if (self::$config === null) {
            self::$log = new QueryLog();
            self::$config = ORMSetup::createAttributeMetadataConfiguration(
                paths: [dirname(__DIR__, 3) . '/src'],
                isDevMode: true,
                proxyDir: sys_get_temp_dir(),
            );
            self::$config->setAutoGenerateProxyClasses(\Doctrine\ORM\Proxy\ProxyFactory::AUTOGENERATE_EVAL);
            self::$config->setMiddlewares([new LoggingMiddleware(self::$log)]);
        }
        $this->queries = self::$log;
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], self::$config);
        $this->em = new EntityManager($connection, self::$config);
        $platform = $connection->getDatabasePlatform();
        $platform->registerDoctrineTypeMapping('uuid_binary', 'binary');
        $platform->registerDoctrineTypeMapping('json', \Doctrine\DBAL\Types\Types::JSON);
        $connection->executeStatement('PRAGMA foreign_keys = ON');

        self::$schema ??= (new SchemaTool($this->em))
            ->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());
        foreach (self::$schema as $statement) {
            $connection->executeStatement($statement);
        }
        // Made by a migration, not by an entity: the enforced access scope reads it.
        $connection->executeStatement('CREATE TABLE work_folder_closure (workspace_id BLOB NOT NULL, '
            . 'ancestor_folder_id BLOB NOT NULL, descendant_folder_id BLOB NOT NULL, depth INTEGER NOT NULL, '
            . 'PRIMARY KEY(ancestor_folder_id, descendant_folder_id))');

        $this->container = new Container();
        new Application($this->container, true);
        $this->container->set(EntityManagerInterface::class, $this->em);
        $this->container->set(\Doctrine\DBAL\Connection::class, $connection);
        $this->container->set(LibraryItemRepositoryInterface::class, LibraryItemRepository::class);
        $this->container->set(LibraryItemFavoriteRepositoryInterface::class, LibraryItemFavoriteRepository::class);
    }

    protected function tearDown(): void
    {
        AccessSerializationContext::clear();
        $this->em->close();
        if ($this->previousMode === null) {
            unset($_ENV['ACCESS_POLICY_MODE']);
        } else {
            $_ENV['ACCESS_POLICY_MODE'] = $this->previousMode;
        }

        parent::tearDown();
    }

    public function testStarringIsIdempotentAndUnstarringWhatIsNotStarredIsNotAnError(): void
    {
        [$owner, , $workspace] = $this->team();
        $image = $this->image($workspace, $owner);

        foreach ([1, 2] as $_) {
            $response = $this->favorite(RequestMethod::PUT, $owner, $workspace, $image);
            self::assertSame(200, $response->getStatusCode());
            $this->em->flush();
            self::assertTrue(json_decode((string) $response->getBody(), true)['is_favorite']);
        }
        self::assertSame(1, $this->starCount());

        foreach ([1, 2] as $_) {
            $response = $this->favorite(RequestMethod::DELETE, $owner, $workspace, $image);
            self::assertSame(200, $response->getStatusCode());
            $this->em->flush();
            self::assertFalse(json_decode((string) $response->getBody(), true)['is_favorite']);
        }
        self::assertSame(0, $this->starCount());

        $other = $this->image($workspace, $owner);
        self::assertSame(
            200,
            $this->favorite(RequestMethod::DELETE, $owner, $workspace, $other)->getStatusCode()
        );
    }

    public function testIsFavoriteIsPersonal(): void
    {
        [$owner, $colleague, $workspace] = $this->team();
        $image = $this->image($workspace, $owner, Visibility::WORKSPACE);
        $video = $this->video($workspace, $owner, Visibility::WORKSPACE);

        $this->favorite(RequestMethod::PUT, $owner, $workspace, $image);
        $this->favorite(RequestMethod::PUT, $owner, $workspace, $video);
        $this->em->flush();
        $this->container = $this->freshServices();

        self::assertSame([true, true], $this->flagsSeenBy($owner, $image, $video));
        self::assertSame([false, false], $this->flagsSeenBy($colleague, $image, $video));
        // Nobody is signed in (a cron serializing): nothing is starred.
        AccessSerializationContext::clear();
        self::assertFalse($this->serialize(new ImageResource($image))['is_favorite']);

        // The colleague's own star does not touch the owner's.
        $this->favorite(RequestMethod::PUT, $colleague, $workspace, $image);
        $this->em->flush();
        $this->favorite(RequestMethod::DELETE, $colleague, $workspace, $image);
        $this->em->flush();
        $this->container = $this->freshServices();
        self::assertSame([true, true], $this->flagsSeenBy($owner, $image, $video));
    }

    public function testAnItemOfAnotherWorkspaceIsNotFoundEvenWhenReadable(): void
    {
        [$owner, , $workspace] = $this->team();
        [$stranger, , $elsewhere] = $this->team('elsewhere');
        // Public: any account can read it, but it is not in the owner's workspace.
        $foreign = $this->image($elsewhere, $stranger, Visibility::PUBLIC);

        try {
            $this->favorite(RequestMethod::PUT, $owner, $workspace, $foreign);
            self::fail('A star must stay in the current workspace.');
        } catch (NotFoundException) {
            self::assertSame(0, $this->starCount());
        }

        // The right workspace named by someone who is not its member.
        $mine = $this->image($workspace, $owner);
        $this->expectException(NotFoundException::class);
        $this->favorite(RequestMethod::PUT, $stranger, $workspace, $mine);
    }

    public function testOnlyImagesAndVideosCanBeStarred(): void
    {
        [$owner, , $workspace] = $this->team();
        $document = \Tests\Support\Fixtures::document($workspace, $owner, 'A document');
        $this->em->persist($document);
        $this->em->flush();

        $this->expectException(UnprocessableEntityException::class);
        $this->favorite(RequestMethod::PUT, $owner, $workspace, $document);
    }

    /** @dataProvider modes */
    public function testAnUnreadableItemCannotBeStarred(string $mode): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = $mode;
        [$owner, $colleague, $workspace] = $this->team();
        $private = $this->image($workspace, $owner, Visibility::PRIVATE);

        try {
            $this->favorite(RequestMethod::PUT, $colleague, $workspace, $private);
            self::fail('A private item of someone else is not found, so not starred.');
        } catch (NotFoundException) {
            $this->em->flush();
            self::assertSame(0, $this->starCount());
        }
    }

    /** @return array<string,array{string}> */
    public static function modes(): array
    {
        return ['shadow' => ['shadow'], 'enforce' => ['enforce']];
    }

    public function testStarringWorksOnceAccessIsGrantedAndStopsShowingWhenItIsWithdrawn(): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = 'enforce';
        [$owner, $colleague, $workspace] = $this->team();
        $image = $this->image($workspace, $owner, Visibility::PRIVATE);
        $grant = new ResourceAccessGrantEntity(
            $workspace,
            ResourceType::LIBRARY_ITEM,
            $image->getId(),
            PrincipalType::USER,
            $colleague->getId(),
            AccessRole::VIEWER,
        );
        $this->em->persist($grant);
        $this->em->flush();

        $this->favorite(RequestMethod::PUT, $colleague, $workspace, $image);
        $this->em->flush();
        self::assertSame([$image->getId()->getValue()->toString()], $this->listedFavorites($colleague, $workspace));

        // The owner withdraws the access: the star stays in the table, the list no longer shows it.
        $this->em->remove($grant);
        $this->em->flush();
        self::assertSame(1, $this->starCount());
        self::assertSame([], $this->listedFavorites($colleague, $workspace));
    }

    public function testAnItemTurnedPrivateDropsOutOfTheFavoritesInShadowMode(): void
    {
        [$owner, $colleague, $workspace] = $this->team();
        $image = $this->image($workspace, $owner, Visibility::WORKSPACE);
        $this->favorite(RequestMethod::PUT, $colleague, $workspace, $image);
        $this->em->flush();
        self::assertCount(1, $this->listedFavorites($colleague, $workspace));

        $image->setVisibility(Visibility::PRIVATE);
        $this->em->flush();

        self::assertSame([], $this->listedFavorites($colleague, $workspace));
        // It is still the owner's own.
        $this->favorite(RequestMethod::PUT, $owner, $workspace, $image);
        $this->em->flush();
        self::assertCount(1, $this->listedFavorites($owner, $workspace));
    }

    /** @dataProvider modes */
    public function testTheFilterListsOnlyMyFavoritesOfThisWorkspace(string $mode): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = $mode;
        [$owner, $colleague, $workspace] = $this->team();
        [, , $elsewhere] = $this->team('other');
        $mine = $this->image($workspace, $owner);
        $notStarred = $this->image($workspace, $owner);
        $theirs = $this->image($workspace, $colleague);
        $this->em->flush();

        $this->star($owner, $mine);
        $this->star($colleague, $theirs);
        // A star kept from another workspace the member also belongs to does not cross over.
        $owner->setCurrentWorkspace($elsewhere);
        $elsewhere->addUser($owner);
        $abroad = $this->image($elsewhere, $owner);
        $this->star($owner, $abroad);
        $owner->setCurrentWorkspace($workspace);

        self::assertSame(
            [$mine->getId()->getValue()->toString()],
            $this->listedFavorites($owner, $workspace)
        );
        self::assertSame(
            [$theirs->getId()->getValue()->toString()],
            $this->listedFavorites($colleague, $workspace)
        );
        self::assertSame(
            [$abroad->getId()->getValue()->toString()],
            $this->listedFavorites($owner, $elsewhere)
        );
        self::assertNotContains($notStarred->getId()->getValue()->toString(), $this->listedFavorites($owner, $workspace));
    }

    public function testTheListIsNewestFirstAndPaginated(): void
    {
        [$owner, , $workspace] = $this->team();
        $images = [];
        for ($i = 0; $i < 5; $i++) {
            $images[] = $this->image($workspace, $owner);
            $this->em->flush();
            usleep(2000);
        }
        // Starred out of order, plus one that is not starred at all.
        foreach ([1, 4, 0, 3] as $index) {
            $this->star($owner, $images[$index]);
        }

        $ids = static fn(array $items): array => array_map(
            static fn(AbstractLibraryItemEntity $item): string => $item->getId()->getValue()->toString(),
            $items
        );
        $handler = $this->listHandler();

        $first = $this->favoritesCommand($owner, $workspace);
        $first->setLimit(2);
        $page1 = $ids(iterator_to_array($handler->handle($first), false));
        self::assertSame($ids([$images[4], $images[3]]), $page1);

        $second = $this->favoritesCommand($owner, $workspace);
        $second->setLimit(2);
        $second->setCursor($page1[1]);
        $page2 = $ids(iterator_to_array($handler->handle($second), false));
        self::assertSame($ids([$images[1], $images[0]]), $page2);

        $third = $this->favoritesCommand($owner, $workspace);
        $third->setLimit(2);
        $third->setCursor($page2[1]);
        self::assertSame([], iterator_to_array($handler->handle($third), false));
    }

    public function testTheListRouteReadsTheFavoriteParameter(): void
    {
        [$owner, , $workspace] = $this->team();
        $starred = $this->image($workspace, $owner);
        $plain = $this->image($workspace, $owner);
        $this->star($owner, $starred);
        AccessSerializationContext::set($owner);

        $call = function (array $query) use ($owner, $workspace): array {
            $request = (new ServerRequest([], [], null, 'GET'))
                ->withQueryParams($query)
                ->withAttribute('type', 'images')
                ->withAttribute(UserEntity::class, $owner)
                ->withAttribute(WorkspaceEntity::class, $workspace);
            $handler = new ListItemsRequestHandler(
                new Dispatcher($this->container),
                new \Ai\Application\Services\PrivateModeContext(),
            );
            $this->container->set(ListLibraryItemsCommandHandler::class, $this->listHandler());

            return array_column(json_decode((string) $handler->handle($request)->getBody(), true)['data'], 'is_favorite', 'id');
        };

        // A plain page carries the flag, read for the whole page in one query (three items, one read).
        $this->image($workspace, $owner);
        $this->container->set(
            LibraryItemFavorites::class,
            new LibraryItemFavorites(new LibraryItemFavoriteRepository($this->em)),
        );
        $this->queries->reset();
        $all = $call([]);
        self::assertCount(3, $all);
        self::assertTrue($all[$starred->getId()->getValue()->toString()]);
        self::assertFalse($all[$plain->getId()->getValue()->toString()]);
        self::assertSame(1, $this->queries->count('library_item_favorite'));

        self::assertSame(
            [$starred->getId()->getValue()->toString() => true],
            $call(['favorite' => '1'])
        );
    }

    public function testTheRepositoryFilterIsOfThisMemberAndThisWorkspace(): void
    {
        [$owner, $colleague, $workspace] = $this->team();
        [, , $elsewhere] = $this->team('other');
        $elsewhere->addUser($owner);
        $mine = $this->image($workspace, $owner, Visibility::WORKSPACE);
        $abroad = $this->image($elsewhere, $owner, Visibility::WORKSPACE);
        $this->star($owner, $mine);
        $this->star($owner, $abroad);

        $listed = fn(UserEntity $user, WorkspaceEntity $in): array => array_map(
            static fn(AbstractLibraryItemEntity $item): string => $item->getId()->getValue()->toString(),
            iterator_to_array((new LibraryItemRepository($this->em))->filterByFavoriteOf($user, $in), false)
        );

        self::assertSame([$mine->getId()->getValue()->toString()], $listed($owner, $workspace));
        self::assertSame([$abroad->getId()->getValue()->toString()], $listed($owner, $elsewhere));
        // The colleague starred nothing, whatever the owner starred.
        self::assertSame([], $listed($colleague, $workspace));
    }

    public function testDeletingTheItemOrTheMemberRemovesTheStar(): void
    {
        [$owner, $colleague, $workspace] = $this->team();
        $image = $this->image($workspace, $owner, Visibility::WORKSPACE);
        $video = $this->video($workspace, $owner, Visibility::WORKSPACE);
        $this->star($colleague, $image);
        $this->star($colleague, $video);
        self::assertSame(2, $this->starCount());

        $this->em->remove($image);
        $this->em->flush();
        self::assertSame(1, $this->starCount());

        // The database removed the star under the unit of work's feet: start again from what it holds.
        $this->em->clear();
        $colleague = $this->em->find(UserEntity::class, $colleague->getId());
        $this->em->remove($colleague);
        $this->em->flush();
        self::assertSame(0, $this->starCount());
    }

    public function testAPageOfResourcesCostsOneQueryForItsStars(): void
    {
        [$owner, , $workspace] = $this->team();
        $items = [];
        for ($i = 0; $i < 6; $i++) {
            $items[] = $i % 2 === 0 ? $this->image($workspace, $owner) : $this->video($workspace, $owner);
        }
        $this->star($owner, $items[0]);
        $this->star($owner, $items[3]);
        $this->em->clear();
        $this->container = $this->freshServices();
        $page = $this->em->getRepository(AbstractLibraryItemEntity::class)->findAll();
        AccessSerializationContext::set($this->em->find(UserEntity::class, $owner->getId()));

        $this->queries->reset();
        $flags = [];
        foreach (FavoritesPreload::page($page) as $item) {
            $resource = $item instanceof ImageEntity ? new ImageResource($item) : new VideoResource($item);
            $flags[$item->getId()->getValue()->toString()] = $this->serialize($resource)['is_favorite'];
        }

        self::assertSame(2, count(array_filter($flags)));
        self::assertTrue($flags[$items[0]->getId()->getValue()->toString()]);
        self::assertTrue($flags[$items[3]->getId()->getValue()->toString()]);
        self::assertSame(1, $this->queries->count('library_item_favorite'));

        // Without the preload the same page asks once per item.
        $this->em->clear();
        $this->container = $this->freshServices();
        $page = $this->em->getRepository(AbstractLibraryItemEntity::class)->findAll();
        AccessSerializationContext::set($this->em->find(UserEntity::class, $owner->getId()));
        $this->queries->reset();
        foreach ($page as $item) {
            $this->serialize($item instanceof ImageEntity ? new ImageResource($item) : new VideoResource($item));
        }
        self::assertSame(6, $this->queries->count('library_item_favorite'));
    }

    public function testTwoStarsAtOnceLeaveOneStarAndNoError(): void
    {
        [$owner, , $workspace] = $this->team();
        $image = $this->image($workspace, $owner);
        // The other request wrote its star after this one looked for it.
        $this->star($owner, $image);
        $real = new LibraryItemFavoriteRepository($this->em);
        $late = new class ($real) implements LibraryItemFavoriteRepositoryInterface {
            public function __construct(private LibraryItemFavoriteRepositoryInterface $real)
            {
            }

            public function add(LibraryItemFavoriteEntity $favorite): bool
            {
                return $this->real->add($favorite);
            }

            public function remove(LibraryItemFavoriteEntity $favorite): void
            {
                $this->real->remove($favorite);
            }

            public function ofUserAndItem(UserEntity $user, AbstractLibraryItemEntity $item): ?LibraryItemFavoriteEntity
            {
                return null;
            }

            public function starredAmong(UserEntity $user, array $itemIds): array
            {
                return $this->real->starredAmong($user, $itemIds);
            }
        };

        $response = $this->favorite(RequestMethod::PUT, $owner, $workspace, $image, [], $late);
        // What the response finalizer does after the handler: it must not meet the unique index.
        $this->em->flush();

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(json_decode((string) $response->getBody(), true)['is_favorite']);
        self::assertTrue($this->em->isOpen());
        self::assertSame(1, $this->starCount());
        self::assertFalse((new LibraryItemFavorites($late))->star($owner, $image));
    }

    public function testAStarIsWrittenAtOnceAndCanBeRemovedInTheSameBreath(): void
    {
        [$owner, , $workspace] = $this->team();
        $image = $this->image($workspace, $owner);
        $favorites = new LibraryItemFavorites(new LibraryItemFavoriteRepository($this->em));

        self::assertTrue($favorites->star($owner, $image));
        self::assertSame(1, $this->starCount());
        self::assertTrue($favorites->unstar($owner, $image));
        $this->em->flush();
        self::assertSame(0, $this->starCount());
        self::assertFalse($favorites->isFavorite($owner, $image));
    }

    /** @dataProvider methods */
    public function testWithoutAWorkspaceNothingIsFoundNorWritten(RequestMethod $method): void
    {
        [$owner, , $workspace] = $this->team();
        $image = $this->image($workspace, $owner);
        $this->star($owner, $image);

        try {
            $this->favorite($method, $owner, null, $image);
            self::fail('No workspace on the request: the item is not found.');
        } catch (NotFoundException) {
            $this->em->flush();
            self::assertSame(1, $this->starCount());
        }
    }

    /** @return array<string,array{RequestMethod}> */
    public static function methods(): array
    {
        return ['star' => [RequestMethod::PUT], 'unstar' => [RequestMethod::DELETE]];
    }

    /** @dataProvider modes */
    public function testUnstarringAlsoNeedsToReadTheItemHere(string $mode): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = $mode;
        [$owner, $colleague, $workspace] = $this->team();
        [$stranger, , $elsewhere] = $this->team('elsewhere');
        $private = $this->image($workspace, $owner, Visibility::PRIVATE);
        $foreign = $this->image($elsewhere, $stranger, Visibility::PUBLIC);

        $refused = 0;
        foreach ([$private, $foreign] as $item) {
            try {
                $this->favorite(RequestMethod::DELETE, $colleague, $workspace, $item);
            } catch (NotFoundException) {
                $refused++;
            }
        }
        self::assertSame(2, $refused, 'Unstarring answers with the item: it must be readable here.');
    }

    /** @dataProvider modes */
    public function testAnUnreadableDocumentIsNotFoundRatherThanRefusedForItsType(string $mode): void
    {
        $_ENV['ACCESS_POLICY_MODE'] = $mode;
        [$owner, $colleague, $workspace] = $this->team();
        [, , $elsewhere] = $this->team('elsewhere');
        // 422 would tell the colleague that this id exists and is a document.
        $document = \Tests\Support\Fixtures::document($workspace, $owner, 'A private document');
        $this->em->persist($document);
        $this->em->flush();

        $notFound = 0;
        foreach ([[$colleague, $workspace], [$owner, $elsewhere], [$owner, null]] as [$user, $in]) {
            try {
                $this->favorite(RequestMethod::PUT, $user, $in, $document);
            } catch (NotFoundException) {
                $notFound++;
            }
        }
        self::assertSame(3, $notFound, 'Not readable here: not found, whatever its type.');
    }

    public function testTheFilterListsNothingWithoutAMemberOrAWorkspace(): void
    {
        [$owner, , $workspace] = $this->team();
        $this->star($owner, $this->image($workspace, $owner, Visibility::PUBLIC));
        $list = fn(ListLibraryItemsCommand $cmd): array => iterator_to_array($this->listHandler()->handle($cmd), false);
        self::assertCount(1, $list($this->favoritesCommand($owner, $workspace)));

        $noWorkspace = new ListLibraryItemsCommand();
        $noWorkspace->user = $owner;
        $noWorkspace->favorites = true;
        self::assertSame([], $list($noWorkspace));

        $nobody = new ListLibraryItemsCommand();
        $nobody->workspace = $workspace;
        $nobody->favorites = true;
        self::assertSame([], $list($nobody));
    }

    public function testThePageIsPreloadedForTheViewerNotForTheAuthor(): void
    {
        [$owner, $colleague, $workspace] = $this->team();
        $items = [];
        for ($i = 0; $i < 4; $i++) {
            $items[] = $this->image($workspace, $owner, Visibility::WORKSPACE);
        }
        // The author starred the first two, the colleague who looks at the page the last one.
        $this->star($owner, $items[0]);
        $this->star($owner, $items[1]);
        $this->star($colleague, $items[3]);
        $this->container = $this->freshServices();
        AccessSerializationContext::set($colleague);

        $this->queries->reset();
        $flags = [];
        foreach (FavoritesPreload::page($items) as $item) {
            $flags[] = $this->serialize(new ImageResource($item))['is_favorite'];
        }

        self::assertSame([false, false, false, true], $flags);
        self::assertSame(1, $this->queries->count('library_item_favorite'));
    }

    public function testApiKeyAndSessionRequestsResolveTheSameMember(): void
    {
        // Both end in UserEntity::class on the request: the handler reads nothing else of the caller.
        [$owner, , $workspace] = $this->team();
        $image = $this->image($workspace, $owner);

        $response = $this->favorite(RequestMethod::PUT, $owner, $workspace, $image, ['X-Api-Key' => 'a-key']);
        $this->em->flush();

        self::assertSame(200, $response->getStatusCode());
        $favorite = $this->em->getRepository(LibraryItemFavoriteEntity::class)->findOneBy([]);
        self::assertSame($owner, $favorite->getUser());
        self::assertSame($workspace, $favorite->getWorkspace());
    }

    // -- helpers ---------------------------------------------------------------

    /** @param array<string,string> $headers */
    private function favorite(
        RequestMethod $method,
        UserEntity $user,
        ?WorkspaceEntity $workspace,
        AbstractLibraryItemEntity $item,
        array $headers = [],
        ?LibraryItemFavoriteRepositoryInterface $stars = null,
    ): \Psr\Http\Message\ResponseInterface {
        $request = (new ServerRequest([], [], null, $method->value, 'php://input', $headers))
            ->withAttribute('id', $item->getId()->getValue()->toString())
            ->withAttribute(UserEntity::class, $user);
        if ($workspace !== null) {
            // UserMiddleware leaves the attribute out when the member has no workspace to act in.
            $request = $request->withAttribute(WorkspaceEntity::class, $workspace);
        }
        AccessSerializationContext::set($user);

        $grants = new ResourceAccessGrantRepository($this->em);
        $access = new LibraryItemAccessControl(
            $this->createStub(Dispatcher::class),
            new LibraryItemReadPolicy(),
            new AccessDecisionService($grants, new AccessResourceDescriptorFactory()),
        );
        // The resources read the stars from the container's service, the handler's own, as in the app.
        $favorites = new LibraryItemFavorites($stars ?? new LibraryItemFavoriteRepository($this->em));
        $this->container->set(LibraryItemFavorites::class, $favorites);
        $handler = new FavoriteItemRequestHandler(new LibraryItemRepository($this->em), $access, $favorites);

        return $handler->handle($request);
    }

    /** @return array{0:bool,1:bool} */
    private function flagsSeenBy(UserEntity $viewer, ImageEntity $image, VideoEntity $video): array
    {
        AccessSerializationContext::set($viewer);

        return [
            $this->serialize(new ImageResource($image))['is_favorite'],
            $this->serialize(new VideoResource($video))['is_favorite'],
        ];
    }

    private function serialize(\JsonSerializable $resource): array
    {
        return json_decode(json_encode($resource), true);
    }

    private function freshServices(): Container
    {
        $this->container->set(
            LibraryItemFavorites::class,
            new LibraryItemFavorites(new LibraryItemFavoriteRepository($this->em)),
        );

        return $this->container;
    }

    private function star(UserEntity $user, AbstractLibraryItemEntity $item): void
    {
        $this->em->persist(new LibraryItemFavoriteEntity($user, $item));
        $this->em->flush();
    }

    private function starCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM library_item_favorite');
    }

    private function favoritesCommand(UserEntity $user, WorkspaceEntity $workspace): ListLibraryItemsCommand
    {
        $cmd = new ListLibraryItemsCommand();
        $cmd->user = $user;
        $cmd->workspace = $workspace;
        $cmd->favorites = true;

        return $cmd;
    }

    private function listHandler(): ListLibraryItemsCommandHandler
    {
        return new ListLibraryItemsCommandHandler(
            new LibraryItemRepository($this->em),
            new AccessQueryScope($this->em->getConnection()),
        );
    }

    /** @return list<string> */
    private function listedFavorites(UserEntity $user, WorkspaceEntity $workspace): array
    {
        return array_map(
            static fn(AbstractLibraryItemEntity $item): string => $item->getId()->getValue()->toString(),
            iterator_to_array($this->listHandler()->handle($this->favoritesCommand($user, $workspace)), false)
        );
    }

    /** @return array{UserEntity,UserEntity,WorkspaceEntity} owner, a colleague, their workspace */
    private function team(string $tag = 'main'): array
    {
        $owner = $this->user("owner-$tag@example.test");
        $colleague = $this->user("colleague-$tag@example.test");
        $workspace = $owner->getCurrentWorkspace();
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);
        $this->em->persist($owner);
        $this->em->persist($colleague);
        $this->em->flush();

        return [$owner, $colleague, $workspace];
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Fav'), new LastName('Tester'));
    }

    private function image(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Visibility $visibility = Visibility::PRIVATE,
    ): ImageEntity {
        $image = new ImageEntity($workspace, $user, new Model('test-image-model'), visibility: $visibility);
        $this->em->persist($image);
        $this->em->flush();

        return $image;
    }

    private function video(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Visibility $visibility = Visibility::PRIVATE,
    ): VideoEntity {
        $video = new VideoEntity($workspace, $user, new Model('test-video-model'), visibility: $visibility);
        $this->em->persist($video);
        $this->em->flush();

        return $video;
    }
}

/** Remembers each statement the connection runs. */
final class QueryLog extends AbstractLogger
{
    /** @var list<string> */
    private array $statements = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) {
            $this->statements[] = (string) $context['sql'];
        }
    }

    public function reset(): void
    {
        $this->statements = [];
    }

    public function count(string $table): int
    {
        return count(array_filter(
            $this->statements,
            static fn(string $sql): bool => stripos($sql, 'SELECT') === 0 && str_contains($sql, $table)
        ));
    }
}
