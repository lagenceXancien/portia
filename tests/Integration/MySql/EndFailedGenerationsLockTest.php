<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\ByokCreditEligibility;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #722 on MySQL: the cron really holds the generation's row (SELECT ... FOR
 * UPDATE) while it decides, and really waits for a webhook that holds it.
 * SQLite writes no FOR UPDATE, so only this suite can show the lock.
 * Each request is its own connection, as two PHP processes would be.
 *
 * Run by CI with the rest of phpunit.mysql.xml (job mysql-migrations, on a
 * disposable MySQL). Locally, only against a throwaway migrated database,
 * never the dev stack's: php vendor/bin/phpunit --configuration phpunit.mysql.xml
 *   --filter EndFailedGenerationsLockTest
 */
final class EndFailedGenerationsLockTest extends MySqlTestCase
{
    private const EMAIL = 'cron-lock-722@example.test';

    /** @var list<Connection> */
    private array $connections = [];

    private string $workspaceId = '';
    private string $itemId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixture();

        $em = $this->request();
        $user = new UserEntity(new Email(self::EMAIL), new FirstName('Cron'), new LastName('Lock'));
        $workspace = $user->getCurrentWorkspace();
        $workspace->setCreditCount(new CreditCount(1000));
        $workspace->allocate(new CreditCount(400));
        $item = new VideoEntity($workspace, $user, new Model('fal-ai/kling-video'));
        $item->setState(State::QUEUED);
        $item->addMeta('reserved_credit', 100);
        (new \ReflectionProperty(AbstractLibraryItemEntity::class, 'createdAt'))
            ->setValue($item, new \DateTimeImmutable('-2 hours'));
        $em->persist($user);
        $em->persist($item);
        $em->flush();
        $em->clear();

        $this->workspaceId = (string) $workspace->getId()->getValue();
        $this->itemId = (string) $item->getId()->getValue();
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->connections = [];

        parent::tearDown();
    }

    /**
     * Catches: refresh removed, lock mode NONE / OPTIMISTIC. A PESSIMISTIC_READ
     * (FOR SHARE) also blocks the FOR UPDATE probe, so that mutant is caught by
     * the lock-mode assertion of the SQLite test instead.
     */
    public function testTheCronHoldsTheRowWhileItReleases(): void
    {
        $probe = $this->newConnection();
        $probe->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $heldDuringRelease = null;

        $cron = $this->request();
        // willDeductCredits() runs inside release(), inside the cron's transaction.
        $byok = $this->createStub(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturnCallback(function () use ($probe, &$heldDuringRelease): bool {
            $probe->beginTransaction();
            try {
                $probe->executeQuery(
                    'SELECT id FROM library_item WHERE id = ? FOR UPDATE',
                    [$this->bytes($this->itemId)],
                    [ParameterType::BINARY],
                );
                $heldDuringRelease = false;
            } catch (LockWaitTimeoutException) {
                $heldDuringRelease = true;
            } finally {
                $probe->rollBack();
            }

            return true;
        });

        $this->runCron($cron, $this->billing($cron, $byok));

        self::assertTrue($heldDuringRelease, 'another request could take the row while the cron decided');
        self::assertSame(State::FAILED->value, $this->storedState());
        self::assertSame(300.0, $this->storedAllocation());
    }

    /** A webhook holding the row: the cron waits, gives up, and writes nothing. */
    public function testTheCronWaitsForAWebhookThatHoldsTheRow(): void
    {
        $webhook = $this->newConnection();
        $webhook->beginTransaction();
        $webhook->executeQuery(
            'SELECT id FROM library_item WHERE id = ? FOR UPDATE',
            [$this->bytes($this->itemId)],
            [ParameterType::BINARY],
        );

        $cron = $this->request();
        $cron->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        // The list is read while the item is still in flight.
        $item = $cron->find(VideoEntity::class, $this->itemId);
        self::assertInstanceOf(VideoEntity::class, $item);
        self::assertSame(State::QUEUED, $item->getState());
        try {
            $this->runCron($cron, $this->billing($cron), $item);
            self::fail('The cron decided while a webhook held the row.');
        } catch (LockWaitTimeoutException) {
            // The lock is real: the cron waited, then gave up.
        }

        // The webhook completes it and commits.
        $webhook->executeStatement(
            'UPDATE library_item SET state = ? WHERE id = ?',
            [State::COMPLETED->value, $this->bytes($this->itemId)],
            [ParameterType::INTEGER, ParameterType::BINARY],
        );
        $webhook->commit();

        // The next pass, still holding the stale QUEUED copy, leaves it alone.
        $this->runCron($cron, $this->billing($cron), $item);

        self::assertSame(State::COMPLETED->value, $this->storedState());
        self::assertSame(400.0, $this->storedAllocation(), 'nothing released for a completed item');
    }

    /** A detached item whose row was deleted is skipped: nothing is released (#726). */
    public function testADetachedItemWhoseRowIsGoneReleasesNothingOnMySql(): void
    {
        $cron = $this->request();
        $item = $cron->find(VideoEntity::class, $this->itemId);
        self::assertInstanceOf(VideoEntity::class, $item);
        $cron->clear(); // as a synchronizer's rollback does
        $this->deleteRow();

        $this->runCron($cron, $this->billing($cron), $item);

        self::assertSame(400.0, $this->storedAllocation(), 'nothing released');
        self::assertFalse($cron->getConnection()->isTransactionActive());
    }

    /** A managed item whose row was deleted: refresh() does nothing on MySQL either, the existence check skips it. */
    public function testAManagedItemWhoseRowIsGoneReleasesNothingOnMySql(): void
    {
        $cron = $this->request();
        $item = $cron->find(VideoEntity::class, $this->itemId);
        self::assertInstanceOf(VideoEntity::class, $item);
        $this->deleteRow();

        $this->runCron($cron, $this->billing($cron), $item);

        self::assertSame(400.0, $this->storedAllocation(), 'nothing released');
        self::assertFalse($cron->getConnection()->isTransactionActive());
    }

    /** find() by its string id reattaches a detached item whose row is still there: not taken for gone. */
    public function testADetachedItemWhoseRowIsThereIsNotTakenForGoneOnMySql(): void
    {
        $cron = $this->request();
        $item = $cron->find(VideoEntity::class, $this->itemId);
        self::assertInstanceOf(VideoEntity::class, $item);
        $cron->clear();

        $this->runCron($cron, $this->billing($cron), $item);

        self::assertSame(State::FAILED->value, $this->storedState());
        self::assertSame(300.0, $this->storedAllocation(), 'released once, through settle()');
    }

    private function deleteRow(): void
    {
        $this->newConnection()->executeStatement(
            'DELETE FROM library_item WHERE id = ?',
            [$this->bytes($this->itemId)],
            [ParameterType::BINARY],
        );
    }

    private function runCron(EntityManagerInterface $em, BillingService $billing, ?VideoEntity $item = null): void
    {
        $item ??= $em->find(VideoEntity::class, $this->itemId);
        self::assertInstanceOf(VideoEntity::class, $item);
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new \ArrayIterator([$item]));

        (new EndFailedGenerations($dispatcher, $billing, $em))(new CronEvent());
    }

    private function billing(EntityManagerInterface $em, ?ByokCreditEligibility $byok = null): BillingService
    {
        if ($byok === null) {
            $byok = $this->createStub(ByokCreditEligibility::class);
            $byok->method('willDeductCredits')->willReturn(true);
        }

        return new BillingService(
            new UsageWindowService(6),
            $byok,
            $this->createStub(EventDispatcherInterface::class),
            'unpaced',
            false,
            new WorkspaceCreditLedger($em),
        );
    }

    private function storedState(): int
    {
        return (int) $this->newConnection()->fetchOne(
            'SELECT state FROM library_item WHERE id = ?',
            [$this->bytes($this->itemId)],
            [ParameterType::BINARY],
        );
    }

    private function storedAllocation(): float
    {
        return (float) $this->newConnection()->fetchOne(
            'SELECT allocated_credit_count FROM workspace WHERE id = ?',
            [$this->bytes($this->workspaceId)],
            [ParameterType::BINARY],
        );
    }

    private function request(): EntityManagerInterface
    {
        $application = $this->service(EntityManagerInterface::class);

        return new EntityManager(
            $this->newConnection(),
            $application->getConfiguration(),
            $application->getEventManager(),
        );
    }

    private function newConnection(): Connection
    {
        $connection = DriverManager::getConnection($this->connection()->getParams());
        $this->connections[] = $connection;

        return $connection;
    }

    private function removeFixture(): void
    {
        $connection = $this->newConnection();
        $userId = $connection->fetchOne('SELECT id FROM user WHERE email = ?', [self::EMAIL]);
        if (!is_string($userId)) {
            return;
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $owned = [
            'library_item' => 'user_id',
            'affiliate' => 'user_id',
            'workspace_user' => 'user_id',
            'workspace' => 'owner_id',
            'user' => 'id',
        ];
        foreach ($owned as $table => $column) {
            $connection->executeStatement(
                'DELETE FROM `' . $table . '` WHERE `' . $column . '` = ?',
                [$userId],
                [ParameterType::BINARY],
            );
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function bytes(string $uuid): string
    {
        return \Ramsey\Uuid\Uuid::fromString($uuid)->getBytes();
    }
}
