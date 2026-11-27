<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\ResourceTrashService;
use Access\Application\Services\TrashPurge;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\{ObjectKey, Size, Storage, Url};
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Emptying the trash takes a meeting's audio with it (26/11): the purge dropped the rows and left the files on the
 * storage, and nothing ever ran it on its own.
 */
final class TrashPurgeTest extends TestCase
{
    private EntityManager $em;
    private DeleteLibraryItemCommandHandler $deleteItem;
    /** @var list<string> Object keys the storage was asked to delete. */
    private array $deleted = [];

    protected function setUp(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $this->em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->em->getConnection()->executeStatement('CREATE TABLE work_folder_closure (workspace_id BLOB NOT NULL, ancestor_folder_id BLOB NOT NULL, '
            . 'descendant_folder_id BLOB NOT NULL, depth INTEGER NOT NULL, PRIMARY KEY(ancestor_folder_id, descendant_folder_id))');

        $files = $this->createMock(FileService::class);
        $files->method('delete')->willReturnCallback(function (AbstractFileEntity $file): void {
            $this->deleted[] = $file->getObjectKey()->value;
        });
        $this->deleteItem = new DeleteLibraryItemCommandHandler(new LibraryItemRepository($this->em), $this->createMock(VectorStoreInterface::class), $files);
    }

    public function testTheTimedPurgeDeletesTheAudioOfWhatIsDue(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = $owner->getCurrentWorkspace();
        $due = $this->meeting($owner, 'due.wav');
        $due->trash($owner, new DateTimeImmutable('-40 days'));
        $recent = $this->meeting($owner, 'recent.wav');
        $recent->trash($owner);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Ancien client', $owner);
        $inside = $this->meeting($owner, 'inside.wav')->setWorkFolder($folder);
        $folder->trash($owner, new DateTimeImmutable('-40 days'));
        foreach ([$owner, $workspace, $folder, $due, $recent, $inside] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $counts = (new TrashPurge($this->em, $this->deleteItem, new SecurityAuditTrail($this->em->getConnection())))->due();

        self::assertEqualsCanonicalizing(['tests/due.wav', 'tests/inside.wav'], $this->deleted, 'the audio leaves the storage');
        self::assertSame(1, $counts['library_item']);
        self::assertSame(1, $counts['work_folder']);
        $this->em->clear();
        self::assertSame(['tests/recent.wav'], $this->fileRows(), 'still in its 30 days, it stays');
    }

    public function testPurgingByHandDeletesTheAudio(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $meeting = $this->meeting($owner, 'by-hand.wav');
        $meeting->trash($owner);
        foreach ([$owner, $owner->getCurrentWorkspace(), $meeting] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $descriptors = new AccessResourceDescriptorFactory();
        $service = new ResourceTrashService(
            new AccessDecisionService($grants, $descriptors),
            $descriptors,
            $this->em,
            new SecurityAuditTrail($this->em->getConnection()),
            $grants,
            $this->deleteItem,
        );

        $service->purge($owner, $meeting);

        self::assertSame(['tests/by-hand.wav'], $this->deleted);
        $this->em->clear();
        self::assertSame([], $this->fileRows());
    }

    private function meeting(UserEntity $owner, string $audio): TranscriptionEntity
    {
        return new TranscriptionEntity(
            $owner->getCurrentWorkspace(),
            $owner,
            new FileEntity(new Storage('local'), new ObjectKey('tests/' . $audio), new Url('https://example.test/' . $audio), new Size(128)),
            new Title('Réunion'),
            new Transcription('Bonjour à tous.', 'fr', 1.5, [['text' => 'Bonjour à tous.', 'start' => 0.0, 'end' => 1.5]]),
            new Model('whisper-1'),
        );
    }

    /** @return list<string> */
    private function fileRows(): array
    {
        return array_map(
            static fn (AbstractFileEntity $file): string => $file->getObjectKey()->value,
            $this->em->getRepository(AbstractFileEntity::class)->findAll(),
        );
    }
}
