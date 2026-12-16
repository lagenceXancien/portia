<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ConversationSummaryEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Repositories\DoctrineOrm\ConversationCompactionRepository;
use Ai\Infrastructure\Repositories\DoctrineOrm\ConversationSummaryRepository;
use Application;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class CompactionAndSummaryDoctrineTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    /** @var array<string,?string> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['DB_DRIVER', 'SQLITE_PATH'] as $key) {
            $this->previousEnvironment[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();
        $this->entityManager = $container->get(EntityManagerInterface::class);

        (new SchemaTool($this->entityManager))->createSchema(
            $this->entityManager->getMetadataFactory()->getAllMetadata(),
        );
    }

    protected function tearDown(): void
    {
        $this->entityManager->close();
        foreach ($this->previousEnvironment as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                continue;
            }
            $_ENV[$key] = $value;
        }

        parent::tearDown();
    }

    public function testDoctrineMappingsAreValidAndRoundTripCompactionSummaryAndTypedMemories(): void
    {
        $validator = new SchemaValidator($this->entityManager);
        $errors = $validator->validateMapping();
        self::assertSame([], $errors, 'All Doctrine entity mappings must be valid: ' . json_encode($errors));

        $user = new UserEntity(
            new Email('compaction-doctrine@example.test'),
            new FirstName('Long'),
            new LastName('Thread'),
        );
        $workspace = $user->getCurrentWorkspace();
        $conversation = new ConversationEntity($workspace, $user);
        $model = new Model('gpt-6-luna');

        $m1 = MessageEntity::userMessage($conversation, new Content('Kickoff'), $user, $model, new CreditCount(0));
        $m2 = MessageEntity::assistantMessage($conversation, new Content('Plan agreed'), $m1, new CreditCount(0), $model);

        $cp = new ConversationCompactionEntity(
            conversation: $conversation,
            upToMessage: $m2,
            summaryText: '## 1. Objectif & contraintes\nKickoff plan.',
            summaryTokens: 20,
            compactedMessageCount: 2,
            model: $model,
            triggerType: ConversationCompactionEntity::TRIGGER_AUTO,
        );

        $summary = new ConversationSummaryEntity(
            $conversation,
            $m2->getId()->getValue(),
            'Discussed kickoff plan and agreed on architecture.',
            'kickoff, architecture, plan',
        );

        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Prefer concise French replies.'),
            kind: MemoryKind::PREFERENCE,
            validUntil: new DateTimeImmutable('+30 days'),
        );

        $this->entityManager->persist($user);
        $this->entityManager->persist($conversation);
        $this->entityManager->persist($cp);
        $this->entityManager->persist($summary);
        $this->entityManager->persist($memory);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reloadedConv = $this->entityManager->find(ConversationEntity::class, $conversation->getId()->getValue());
        self::assertInstanceOf(ConversationEntity::class, $reloadedConv);

        $compactionRepo = new ConversationCompactionRepository($this->entityManager);
        $snapshots = $compactionRepo->forConversation($reloadedConv);
        self::assertArrayHasKey((string) $m2->getId()->getValue(), $snapshots);
        self::assertSame(2, $snapshots[(string) $m2->getId()->getValue()]->compactedMessageCount);

        $summaryRepo = new ConversationSummaryRepository($this->entityManager);
        $byId = $summaryRepo->findByConversationId($conversation->getId());
        self::assertNotNull($byId);
        self::assertSame($conversation->getId()->getValue()->toString(), $byId->getConversationId()->toString());

        $byIds = $summaryRepo->findByConversationIds([$conversation->getId()]);
        self::assertArrayHasKey($conversation->getId()->getValue()->toString(), $byIds);

        $found = $summaryRepo->searchForUser($user, $workspace, 'architecture kickoff', 5);
        self::assertCount(1, $found);
        self::assertStringContainsString('Discussed kickoff plan', $found[0]->getSummaryText());

        $reloadedMem = $this->entityManager->find(MemoryEntity::class, $memory->getId()->getValue());
        self::assertInstanceOf(MemoryEntity::class, $reloadedMem);
        self::assertSame(MemoryKind::PREFERENCE, $reloadedMem->getKind());
        self::assertNotNull($reloadedMem->getValidUntil());
        self::assertFalse($reloadedMem->isTemporary());
    }
}
