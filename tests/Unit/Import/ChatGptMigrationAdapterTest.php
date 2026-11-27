<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\MessageRole;
use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\Services\MigrationAdapterInterface;
use Import\Domain\ValueObjects\ImportJobStatus;
use Import\Domain\ValueObjects\ImportSource;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptAttachmentStore;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptConversationBuilder;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportFiles;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportArchive;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptExportReader;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlan;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlanRow;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptImportPlanner;
use Import\Infrastructure\Adapters\ChatGpt\ChatGptMigrationAdapter;
use Import\Infrastructure\Listeners\ProcessImportJobs;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\Collections\ServiceCollection;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryImportJobRepository;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\TemporaryDirectory;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Import des conversations ChatGPT : l'adaptateur recrée les conversations
 * depuis l'archive, avec leurs dates, leur chaînage et leurs images, et la
 * tâche planifiée n'importe jamais deux fois la même conversation.
 */
final class ChatGptMigrationAdapterTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/import/chatgpt';

    private string $root = '';

    private PrivateStorageInterface $storage;

    private UserEntity $user;

    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/avatawork-chatgpt-import-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/storage', 0700, true);
        $this->storage = new PrivateStorage(new LocalFilesystemAdapter($this->root . '/storage'));
        [$this->user, $this->workspace] = Fixtures::userAndWorkspace();
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->root);
    }

    public function testLesConversationsSontRecreeesAvecDatesChainageEtImages(): void
    {
        $job = $this->job();
        $adapter = $this->adapter();

        self::assertTrue($adapter->supports($job->getFile()));
        self::assertSame(2, $adapter->count($job->getFile()));
        $adapter->prepare($job);
        self::assertSame(2, $job->getTotalCount());

        $imported = iterator_to_array($adapter->parse($job), false);
        self::assertCount(2, $imported);
        self::assertContainsOnlyInstancesOf(ConversationEntity::class, $imported);

        /** @var ConversationEntity $plan */
        $plan = $this->titled($imported, 'Plan marketing Exemple');
        self::assertSame('0a1b2c3d-1111-4222-8333-444455556666', $plan->getMeta('_original_id'));
        self::assertSame('2025-03-10T09:00:00+00:00', $plan->getCreatedAt()->format(DATE_ATOM));
        self::assertSame('2025-03-10T09:05:30+00:00', $plan->getUpdatedAt()?->format(DATE_ATOM));

        /** @var list<MessageEntity> $messages */
        $messages = iterator_to_array($plan->getMessages(), false);
        self::assertCount(5, $messages);
        self::assertSame(MessageRole::USER, $messages[0]->getRole());
        self::assertNull($messages[0]->getParent());
        self::assertSame(MessageRole::ASSISTANT, $messages[1]->getRole());
        self::assertSame($messages[0], $messages[1]->getParent());
        self::assertSame($messages[3], $messages[4]->getParent(), 'two answers in a row stay chained');
        self::assertSame('2025-03-10T09:00:40+00:00', $messages[1]->getCreatedAt()->format(DATE_ATOM));
        self::assertSame('test-default-model', $messages[0]->getModel()->value, 'the default chat model of the option');
        self::assertSame('Ajoute le logo.', $messages[2]->getContent()->value);

        $files = iterator_to_array($messages[2]->getFiles(), false);
        self::assertCount(1, $files);
        self::assertInstanceOf(ImageFileEntity::class, $files[0]);
        self::assertSame(4, $files[0]->getWidth()->value);
        self::assertSame(PrivateStorageInterface::LOOKUP_KEY, $files[0]->getStorage()->value);
        self::assertTrue(
            $this->storage->fileExists($files[0]->getObjectKey()->value),
            'the image is in the private storage',
        );

        $named = iterator_to_array($messages[4]->getFiles(), false);
        self::assertCount(1, $named, 'the image named after a URL is attached too');
        self::assertMatchesRegularExpression(
            '#/[0-9a-f]{8}-utm_source-chatgpt-id-7\.png$#',
            $named[0]->getObjectKey()->value,
            'its object key is made safe',
        );

        $adapter->cleanup($job);
        self::assertSame([], iterator_to_array($adapter->parse($job), false), 'nothing is left once cleaned up');
    }

    public function testLaTachePlanifieeImporteUneFoisEtIgnoreLesDoublons(): void
    {
        $library = new InMemoryLibraryItemRepository();
        $persisted = [];
        $entities = $this->createMock(EntityManagerInterface::class);
        $remember = static function (object $entity) use (&$persisted, $library): void {
            $persisted[] = $entity;
            if ($entity instanceof ConversationEntity) {
                $library->add($entity);
            }
        };
        $entities->method('persist')->willReturnCallback($remember);
        $listener = $this->listener($library, $entities);

        $first = $this->job();
        $listener(new CronEvent());
        self::assertSame(ImportJobStatus::COMPLETED, $first->getStatus());
        self::assertSame(2, $first->getProcessedCount());
        self::assertSame(0, $first->getSkippedCount());
        self::assertCount(
            2,
            array_filter($persisted, static fn (object $entity): bool => $entity instanceof ConversationEntity),
        );
        /** @var ConversationEntity $conversation */
        $conversation = $library->ofExternalId(new ExternalId('chatgpt:1b2c3d4e-2222-4333-8444-555566667777'));
        self::assertSame("Atelier d'idées", $conversation->getTitle()->value);
        self::assertNull(
            $conversation->getMeta('_original_id'),
            'the temporary key is replaced by the migration record',
        );
        self::assertSame('chatgpt', $conversation->getMeta('migration')['provider']);

        // The same export given a second time: every conversation is a duplicate.
        $second = $this->job();
        $listener(new CronEvent());
        self::assertSame(ImportJobStatus::COMPLETED, $second->getStatus());
        self::assertSame(2, $second->getSkippedCount());
        self::assertSame(['duplicate' => 2], $second->getMeta('skip_reasons'));
        self::assertCount(
            2,
            array_filter($persisted, static fn (object $entity): bool => $entity instanceof ConversationEntity),
        );
    }

    /** An export holding the same conversation twice (a file re-exported under another name) imports it once. */
    public function testUneConversationEnDoubleDansLExportNEstPlanifieeQuUneFois(): void
    {
        $plan = (new ChatGptImportPlanner(new ChatGptExportReader(), $this->files(), new InMemoryLibraryItemRepository()))
            ->plan($this->exportWithACopy(), $this->workspace, $this->user);

        $statuses = array_count_values(array_map(static fn (ChatGptImportPlanRow $row): string => $row->status, $plan->rows));
        self::assertSame(2, $statuses[ChatGptImportPlan::NEW] ?? 0);
        self::assertSame(1, $statuses[ChatGptImportPlan::ALREADY_IMPORTED] ?? 0);
    }

    /** Two copies in the same batch: the first is only persisted, not flushed, and the second must still be seen. */
    public function testDeuxCopiesDansLeMemeLotNeDonnentQuUneConversation(): void
    {
        $library = new InMemoryLibraryItemRepository();
        $persisted = [];
        $entities = $this->createMock(EntityManagerInterface::class);
        // Persist without adding to the library: the database does not see the batch before the flush.
        $entities->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $planner = new ChatGptImportPlanner(new ChatGptExportReader(), $this->files(), new InMemoryLibraryItemRepository());
        $plan = $planner->plan($this->exportWithACopy(), $this->workspace, $this->user);
        // Forced to "new", as an older plan or another tool could pack them.
        $rows = array_map(static fn (ChatGptImportPlanRow $row): ChatGptImportPlanRow => new ChatGptImportPlanRow(
            $row->path, ChatGptImportPlan::NEW, $row->title, $row->counts, $row->localFiles,
        ), $plan->rows);
        $job = $this->job(new ChatGptImportPlan($this->workspace, $this->user, $rows));

        $this->listener($library, $entities)(new CronEvent());

        self::assertSame(ImportJobStatus::COMPLETED, $job->getStatus());
        self::assertCount(2, array_filter($persisted, static fn (object $entity): bool => $entity instanceof ConversationEntity));
        self::assertSame(['duplicate' => 1], $job->getMeta('skip_reasons'));
    }

    /** A database error is not "not imported yet": the job stops instead of importing a second copy. */
    public function testUneErreurDeBaseArreteLeTravailAuLieuDImporter(): void
    {
        $library = $this->createMock(\Ai\Domain\Repositories\LibraryItemRepositoryInterface::class);
        $library->method('filterByWorkspace')->willReturnSelf();
        $library->method('ofExternalId')->willThrowException(new \RuntimeException('Connection lost'));
        $entities = $this->createMock(EntityManagerInterface::class);
        $entities->expects(self::never())->method('persist');
        $job = $this->job();

        (new ProcessImportJobs(new InMemoryImportJobRepository($this->jobs), $library, $this->collection(), $entities))(new CronEvent());

        self::assertSame(ImportJobStatus::FAILED, $job->getStatus());
    }

    /** The fixtures plus a renamed copy of one conversation's folder. */
    private function exportWithACopy(): string
    {
        $export = $this->root . '/export-copie';
        $copy = static function (string $from, string $to) use (&$copy): void {
            is_dir($to) || mkdir($to, 0700, true);
            foreach (scandir($from) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                is_dir("$from/$name") ? $copy("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
            }
        };
        $copy(self::FIXTURES, $export);
        $copy(self::FIXTURES . '/Atelier-idees-1b2c3d4e', $export . '/Atelier-idees-copie-9f9f9f9f');

        return $export;
    }

    /** @var list<ImportJobEntity> */
    private array $jobs = [];

    /** An import job whose archive holds the two fixture conversations, as the command packs them. */
    private function job(?ChatGptImportPlan $plan = null): ImportJobEntity
    {
        $reader = new ChatGptExportReader();
        $library = new InMemoryLibraryItemRepository();
        $planner = new ChatGptImportPlanner($reader, $this->files(), $library);
        $plan ??= $planner->plan(self::FIXTURES, $this->workspace, $this->user);
        $archive = (new ChatGptExportArchive($this->storage, $this->remover()))->write($plan);
        $key = 'imports/chatgpt/test/' . bin2hex(random_bytes(4)) . '.zip';
        $this->storage->write($key, (string) file_get_contents($archive));
        $size = (int) filesize($archive);
        unlink($archive);

        $file = new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($key),
            new Url(),
            new Size($size),
        );
        $source = new ImportSource(ChatGptMigrationAdapter::KEY);
        $job = new ImportJobEntity($this->workspace, $this->user, $source, $file);
        $this->jobs[] = $job;

        return $job;
    }

    private function adapter(): ChatGptMigrationAdapter
    {
        return new ChatGptMigrationAdapter(
            $this->storage,
            new ChatGptExportReader(),
            $this->files(),
            new ChatGptConversationBuilder(new ChatGptAttachmentStore($this->storage), 'test-default-model'),
        );
    }

    /** Removals are confined to a temporary directory of this test. */
    private function remover(): SafeFileRemover
    {
        return new SafeFileRemover(temporaryDir: $this->root . '/work');
    }

    private function files(): ChatGptExportFiles
    {
        return new ChatGptExportFiles(new ChatGptExportReader(), $this->remover());
    }

    private function listener(
        InMemoryLibraryItemRepository $library,
        EntityManagerInterface $entities,
    ): ProcessImportJobs {
        $jobs = new InMemoryImportJobRepository($this->jobs);

        return new ProcessImportJobs($jobs, $library, $this->collection(), $entities);
    }

    private function collection(): ServiceCollection
    {
        $collection = new ServiceCollection($this->createMock(ContainerInterface::class));
        $collection->add(ChatGptMigrationAdapter::KEY, $this->adapter(), MigrationAdapterInterface::class);

        return $collection;
    }

    /** @param list<ConversationEntity> $conversations */
    private function titled(array $conversations, string $title): ConversationEntity
    {
        foreach ($conversations as $conversation) {
            if ($conversation->getTitle()->value === $title) {
                return $conversation;
            }
        }
        self::fail('No conversation titled ' . $title);
    }
}
