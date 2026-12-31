<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\{Model, State};
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Application;
use Billing\Domain\Services\{BillingService, ByokCreditEligibility, UsageWindowService, WorkspaceCreditLedger};
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Une génération d'une heure n'a pas forcément échoué : on demande d'abord à
 * son fournisseur, et seule une tâche vraiment perdue est abandonnée. Et le
 * cron ne doit jamais écraser ce qu'un webhook a terminé entre sa liste et son
 * écriture (#722). Vrai EntityManager sur SQLite, vrai listener.
 */
final class EndFailedGenerationsTest extends TestCase
{
    private EntityManagerInterface $em;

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
        $this->em = $container->get(EntityManagerInterface::class);

        (new SchemaTool($this->em))->createSchema(
            $this->em->getMetadataFactory()->getAllMetadata(),
        );
    }

    protected function tearDown(): void
    {
        $this->em->close();
        foreach ($this->previousEnvironment as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                continue;
            }
            $_ENV[$key] = $value;
        }

        parent::tearDown();
    }

    public function testAGenerationStillRunningAtItsProviderIsNotDeclaredFailed(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $item = fn (string $age, ?string $falId) => $this->video($workspace, $user, $age, $falId);

        $running = $item('-2 hours', 'fal-running');
        $done = $item('-3 hours', 'fal-done');
        $lost = $item('-25 hours', 'fal-lost');
        $orphan = $item('-2 hours', null);
        $this->save($user, $running, $done, $lost, $orphan);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            // fal répond « terminé » pour une seule d'entre elles ; le traitement la facture.
            if ($video->getMeta('falai_id') === 'fal-done') {
                $this->setStateInDatabase($video, State::COMPLETED);
                $video->setState(State::COMPLETED);
            }
            return $video;
        });

        $this->runCron([$running, $done, $lost, $orphan], $fal);

        $this->assertStoredState(State::QUEUED, $running, 'encore en cours chez fal : on attend');
        $this->em->refresh($running);
        self::assertTrue($running->hasMeta('provider_checked_at'));
        $this->assertStoredState(State::COMPLETED, $done, 'terminée chez fal : le résultat gagne');
        $this->assertStoredState(State::FAILED, $lost, 'au-delà de 24 h : abandonnée comme avant');
        $this->assertStoredState(State::FAILED, $orphan, 'sans fournisseur à interroger : comme avant');
        // Seules les deux abandonnées rendent leur réservation (100 chacune).
        self::assertEqualsWithDelta(200.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testAGenerationWaitingAtItsProviderIsMarkedAsCheckedInTheDatabase(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $running = $this->video($workspace, $user, '-2 hours', 'fal-running');
        $this->save($user, $running);
        $id = $running->getId();

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnArgument(0);

        $this->runCron([$running], $fal);

        // Read back from the database, not from the cron's own copy.
        $this->em->clear();
        $stored = $this->em->find(VideoEntity::class, $id);
        self::assertTrue($stored->hasMeta('provider_checked_at'));
        self::assertSame(State::QUEUED, $stored->getState());
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testAStuckGenerationFailsAndReleasesItsReservationExactlyOnce(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $stuck = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $stuck);

        // Two real passes: the list is read from the database each time, as
        // ListLibraryItemsCommand does, so the second one no longer finds it.
        $this->runCron([$stuck], null, true, true);
        $this->runCron([$stuck], null, true, true);

        $this->assertStoredState(State::FAILED, $stuck);
        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testDraftQueuedAndProcessingGenerationsAreAllEnded(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $items = [];
        foreach ([State::DRAFT, State::QUEUED, State::PROCESSING] as $state) {
            $items[] = $this->video($workspace, $user, '-2 hours', null, $state);
        }
        $this->save($user, ...$items);

        $this->runCron($items);

        foreach ($items as $item) {
            $this->assertStoredState(State::FAILED, $item);
        }
        self::assertEqualsWithDelta(100.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testAGenerationAlreadyEndedInTheDatabaseIsLeftAlone(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $failed = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $failed);
        // Another pass (or a webhook) ended it after the list was read.
        $this->setStateInDatabase($failed, State::FAILED);

        $this->runCron([$failed], null, true);

        $this->assertStoredState(State::FAILED, $failed);
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'rien n\'est rendu une 2e fois');
    }

    public function testAWebhookCompletingAGenerationDuringThePassIsNotOverwritten(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $first = $this->video($workspace, $user, '-2 hours', 'fal-slow');
        $second = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $first, $second);
        $allocatedBefore = $this->storedAllocation($workspace);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) use ($second) {
            // fal is slow (HTTP call): meanwhile the webhook of the second item
            // completes it in the database. The cron's copy of it is now stale.
            $this->setStateInDatabase($second, State::COMPLETED);
            return $video;
        });

        $this->runCron([$first, $second], $fal, true);

        $this->assertStoredState(State::COMPLETED, $second, 'le webhook a terminé : le cron ne réécrit pas FAILED');
        self::assertEqualsWithDelta($allocatedBefore, $this->storedAllocation($workspace), 0.0001, 'et ne rend rien une 2e fois');
    }

    public function testAMissionTakeFailsWithoutReleasingAnythingOnTheWorkspace(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $take = $this->video($workspace, $user, '-2 hours', null);
        $take->addMeta('paid_by_mission', 'mission-1');
        $this->save($user, $take);

        $this->runCron([$take]);

        $this->assertStoredState(State::FAILED, $take);
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'the mission paid for it');
    }

    public function testTheReleaseKeepsAReservationMadeByAnotherRequestMeanwhile(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $stuck = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $stuck);
        // Another request reserves 200 after the cron loaded the workspace.
        $meta = $this->em->getClassMetadata(WorkspaceEntity::class);
        $this->em->getConnection()->executeStatement(
            sprintf('UPDATE %s SET %s = 600', $meta->getTableName(), $meta->getColumnName('allocated.value')),
        );

        $this->runCron([$stuck], null, true);

        $this->assertStoredState(State::FAILED, $stuck);
        self::assertEqualsWithDelta(500.0, $this->storedAllocation($workspace), 0.0001, 'only this job\'s 100 leave');
    }

    public function testTheFailureAndTheReleaseAreFlushedWhileTheRowLockIsHeld(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $stuck = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $stuck);

        // Every flush that carries the failed state (and so the release with it)
        // must happen while the transaction that holds the row lock is open.
        $flushesOfTheFailure = [];
        $this->em->getEventManager()->addEventListener(['onFlush'], new class ($this->em, $stuck, $flushesOfTheFailure) {
            /** @param list<bool> $log */
            public function __construct(
                private EntityManagerInterface $em,
                private AbstractLibraryItemEntity $item,
                private array &$log,
            ) {
            }

            public function onFlush(): void
            {
                if ($this->item->getState() === State::FAILED) {
                    $this->log[] = $this->em->getConnection()->isTransactionActive();
                }
            }
        });

        $this->runCron([$stuck]);

        self::assertNotEmpty($flushesOfTheFailure);
        self::assertNotContains(false, $flushesOfTheFailure, 'the failure is never written after the lock is released');
        // Written at once: no later flush is needed to see the failure and the release.
        $this->assertStoredState(State::FAILED, $stuck);
        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001);
    }

    /**
     * SQLite writes no FOR UPDATE, so the stored state cannot show the lock.
     * What can be pinned here: the item is reread with a pessimistic WRITE lock
     * (not NONE, OPTIMISTIC or READ), inside the open transaction, and before
     * the ledger locks the workspace (the order the webhooks use). Doctrine
     * turns this call into SELECT ... FOR UPDATE on MySQL.
     */
    public function testTheItemIsRereadUnderAWriteLockInsideTheTransactionBeforeTheWorkspace(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $stuck = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $stuck);

        $spy = new class ($this->em) extends EntityManagerDecorator {
            /** @var list<array{0:string,1:object,2:mixed,3:bool}> */
            public array $calls = [];

            public function refresh(object $object, LockMode|int|null $lockMode = null): void
            {
                $this->calls[] = ['refresh', $object, $lockMode, $this->getConnection()->isTransactionActive()];
                parent::refresh($object, $lockMode);
            }

            public function getUnitOfWork(): \Doctrine\ORM\UnitOfWork
            {
                $this->calls[] = ['unitOfWork', $this, null, $this->getConnection()->isTransactionActive()];
                return parent::getUnitOfWork();
            }

            public function lock(object $object, LockMode|int $lockMode, \DateTimeInterface|int|null $lockVersion = null): void
            {
                $this->calls[] = ['lock', $object, $lockMode, $this->getConnection()->isTransactionActive()];
                parent::lock($object, $lockMode, $lockVersion);
            }
        };

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new \ArrayIterator([$stuck]));
        (new EndFailedGenerations($dispatcher, $this->billing($spy), $spy))(new CronEvent());

        self::assertNotEmpty($spy->calls, 'the item is reread before it is decided');
        [$first, $object, $mode, $inTransaction] = $spy->calls[0];
        self::assertSame('refresh', $first, 'the item is locked first, before the existence check and the workspace');
        self::assertSame($stuck, $object);
        self::assertSame(LockMode::PESSIMISTIC_WRITE, $mode, 'FOR UPDATE, not a plain read');
        self::assertTrue($inTransaction);

        $workspaceLocks = array_values(array_filter(
            $spy->calls,
            static fn (array $call) => $call[0] === 'lock' && $call[1] instanceof WorkspaceEntity,
        ));
        self::assertCount(1, $workspaceLocks, 'the ledger locks the workspace once, after the item');
        self::assertTrue($workspaceLocks[0][3], 'the workspace lock is taken inside the same transaction');

        $this->assertStoredState(State::FAILED, $stuck);
        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001);
    }

    /**
     * A webhook that finished the item may leave it UNREAD (finished, not yet
     * seen): not in flight either. Catches a re-check narrowed to COMPLETED or
     * FAILED instead of isInFlight().
     */
    public function testAGenerationAWebhookLeftUnreadIsNotOverwritten(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $item = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $item);
        $this->setStateInDatabase($item, State::UNREAD);

        $this->runCron([$item], null, true);

        $this->assertStoredState(State::UNREAD, $item, 'finished by the webhook: not overwritten');
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'and nothing is released');
    }

    /**
     * The provider is an HTTP call: made inside the transaction it would keep
     * the row (and every webhook of that item) waiting for the provider.
     */
    public function testTheProviderIsAskedBeforeAnyTransactionIsOpened(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $running = $this->video($workspace, $user, '-2 hours', 'fal-running');
        $lost = $this->video($workspace, $user, '-25 hours', 'fal-lost');
        $this->save($user, $running, $lost);

        $openDuringSync = [];
        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) use (&$openDuringSync) {
            $openDuringSync[] = $this->em->getConnection()->isTransactionActive();
            return $video;
        });

        $this->runCron([$running, $lost], $fal);

        self::assertSame([false, false], $openDuringSync, 'no row lock is held while the provider answers');
        $this->assertStoredState(State::QUEUED, $running);
        $this->assertStoredState(State::FAILED, $lost);
    }

    public function testAnItemTheProviderAlreadySettledIsNotLockedAgain(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $done = $this->video($workspace, $user, '-3 hours', 'fal-done');
        $this->save($user, $done);

        $spy = new class ($this->em) extends EntityManagerDecorator {
            public int $refreshes = 0;

            public function refresh(object $object, LockMode|int|null $lockMode = null): void
            {
                $this->refreshes++;
                parent::refresh($object, $lockMode);
            }
        };
        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            $this->setStateInDatabase($video, State::COMPLETED);
            $video->setState(State::COMPLETED);
            return $video;
        });
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new \ArrayIterator([$done]));

        (new EndFailedGenerations($dispatcher, $this->billing($spy), $spy, $fal))(new CronEvent());

        self::assertSame(0, $spy->refreshes, 'the provider settled it: no row lock, no transaction');
        $this->assertStoredState(State::COMPLETED, $done);
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testWhatAnEarlierTaskLeftPendingSurvivesTheRollbackOfAnItem(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $stuck = $this->video($workspace, $user, '-2 hours', null);
        $other = $this->video($workspace, $user, '-30 minutes', null);
        $this->save($user, $stuck, $other);
        // An earlier listener of the same run changed something and left it
        // pending: cron.php flushes only once, at the very end.
        $other->addMeta('earlier_task', 'done');
        // The item's transaction then fails and rolls back after its flush.
        $this->em->getEventManager()->addEventListener(['postFlush'], new class ($this->em) {
            public function __construct(private EntityManagerInterface $em)
            {
            }

            public function postFlush(): void
            {
                if ($this->em->getConnection()->isTransactionActive()) {
                    throw new \RuntimeException('deadlock victim');
                }
            }
        });

        try {
            $this->runCron([$stuck]);
            self::fail('The item\'s transaction should have failed.');
        } catch (\RuntimeException $failure) {
            self::assertSame('deadlock victim', $failure->getMessage());
        }

        $this->assertStoredState(State::QUEUED, $stuck, 'rolled back');
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'rolled back');
        $this->em->clear();
        $stored = $this->em->find(VideoEntity::class, $other->getId());
        self::assertSame('done', $stored->getMeta('earlier_task'), 'written before the transaction, not lost with it');
    }

    public function testWhatAnEarlierTaskLeftPendingIsWrittenBeforeASynchronizerCanClearIt(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $first = $this->video($workspace, $user, '-2 hours', 'fal-slow');
        $other = $this->video($workspace, $user, '-30 minutes', null);
        $this->save($user, $first, $other);
        // Left pending by an earlier task of the run; cron.php flushes only at the end.
        $other->addMeta('earlier_task', 'done');

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            $this->em->clear(); // as the synchronizers do after a rollback
            return $this->em->find(VideoEntity::class, $video->getId());
        });

        $this->runCron([$first], $fal);

        $this->em->clear();
        self::assertSame('done', $this->em->find(VideoEntity::class, $other->getId())->getMeta('earlier_task'));
    }

    public function testItemsListedAfterASynchronizerClearedTheEntityManagerAreStillEnded(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $first = $this->video($workspace, $user, '-2 hours', 'fal-slow');
        $second = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $first, $second);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            // As the fal and Luma synchronizers do after a rollback.
            $this->em->clear();
            return $video;
        });

        $this->runCron([$first, $second], $fal);

        // The second one, detached by the clear, is still failed and released once.
        $this->assertStoredState(State::FAILED, $second);
        $this->assertStoredState(State::QUEUED, $first);
        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001);
    }

    public function testADetachedItemWhoseRowIsGoneReleasesNothing(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $last = $this->cronWithAGoneDetachedItem($workspace, $user, mission: false);

        // The cron cannot know whether a webhook settled it before the deletion (#726).
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'skipped, nothing released, no exception');
        $this->assertStoredState(State::FAILED, $last, 'and the rest of the batch goes on');
    }

    public function testADetachedMissionTakeWhoseRowIsGoneReleasesNothing(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $last = $this->cronWithAGoneDetachedItem($workspace, $user, mission: true);

        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001);
        $this->assertStoredState(State::FAILED, $last);
    }

    /**
     * The fal synchronizer of the first item clears the EntityManager and the
     * second item (detached by it) is deleted meanwhile; a third one follows.
     * Returns the third, still attached by the loop.
     */
    private function cronWithAGoneDetachedItem(WorkspaceEntity $workspace, UserEntity $user, bool $mission): VideoEntity
    {
        $first = $this->video($workspace, $user, '-2 hours', 'fal-slow');
        $gone = $this->video($workspace, $user, '-2 hours', null);
        $last = $this->video($workspace, $user, '-2 hours', null);
        if ($mission) {
            $gone->addMeta('paid_by_mission', 'mission-1');
        }
        // Only the gone one reserves: keeps the arithmetic readable.
        $last->addMeta('reserved_credit', 0);
        $this->save($user, $first, $gone, $last);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) use ($gone) {
            $this->em->clear();
            $meta = $this->em->getClassMetadata(AbstractLibraryItemEntity::class);
            $this->em->getConnection()->executeStatement(
                sprintf('DELETE FROM %s WHERE hex(id) = ?', $meta->getTableName()),
                [strtoupper($gone->getId()->getValue()->getHex()->toString())],
            );
            return $this->em->find(VideoEntity::class, $video->getId()) ?? $video;
        });

        $this->runCron([$first, $gone, $last], $fal);

        return $last;
    }

    /**
     * A synchronizer that rolled back clears the EntityManager. The item after
     * it is detached, and sync() on a detached item always fails: it must get a
     * managed one, so the provider is still asked (and a generation the
     * provider finished is not failed for being over 24 h old).
     */
    public function testTheProviderIsStillAskedForItemsDetachedByAnEarlierSynchronizerClear(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $first = $this->video($workspace, $user, '-2 hours', 'fal-first');
        $old = $this->video($workspace, $user, '-25 hours', 'fal-old');
        $this->save($user, $first, $old);

        $managedWhenAsked = [];
        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) use (&$managedWhenAsked) {
            $managedWhenAsked[$video->getMeta('falai_id')] = $this->em->contains($video);
            if ($video->getMeta('falai_id') === 'fal-first') {
                $this->em->clear(); // as after a rollback
                return $this->em->find(VideoEntity::class, $video->getId());
            }
            // fal finished the old one: its result and bill are applied.
            $this->setStateInDatabase($video, State::COMPLETED);
            $video->setState(State::COMPLETED);
            return $video;
        });

        $this->runCron([$first, $old], $fal);

        self::assertSame(['fal-first' => true, 'fal-old' => true], $managedWhenAsked, 'every provider check gets a managed item');
        $this->assertStoredState(State::COMPLETED, $old, 'the provider answered: not failed for its age');
        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001);
    }

    /**
     * refresh() on a deleted row throws nothing and leaves the entity as listed:
     * the listener checks the row exists, and skips it. Nothing is released (#726).
     */
    public function testAGenerationDeletedDuringThePassReleasesNothing(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $gone = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $gone);
        $this->deleteRow($gone);

        $this->runCron([$gone], null, true);

        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'no release, no exception');
    }

    /**
     * A row deleted while its generation still runs at the provider: not marked
     * as checked, not released. Same as a gone item without a provider.
     */
    public function testAGoneItemStillRunningAtItsProviderReleasesNothing(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $gone = $this->video($workspace, $user, '-2 hours', 'fal-running');
        $this->save($user, $gone);
        $this->deleteRow($gone);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnArgument(0); // still running at fal

        $this->runCron([$gone], $fal, true);

        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM library_item'), 'nothing was written back');
    }

    /**
     * A webhook completes the generation and releases its reservation, then the
     * row is deleted, all while the cron holds the stale in-flight copy
     * (detached by an earlier synchronizer's clear()). A second release would
     * remove another generation's hold.
     */
    public function testAWebhookSettledThenDeletedDetachedItemIsNotReleasedAgain(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $first = $this->video($workspace, $user, '-2 hours', 'fal-first');
        $gone = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $first, $gone);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) use ($gone, $workspace) {
            $this->em->clear();
            $this->webhookSettlesThenRowIsDeleted($gone, $workspace);
            $video = $this->em->find(VideoEntity::class, $video->getId());
            $video->setState(State::COMPLETED); // fal settled the first one
            return $video;
        });

        $this->runCron([$first, $gone], $fal);

        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001, 'the webhook already released it');
    }

    /** Same on the managed path: refresh() of a deleted row is a no-op. */
    public function testAWebhookSettledThenDeletedManagedItemIsNotReleasedAgain(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $gone = $this->video($workspace, $user, '-2 hours', null);
        $this->save($user, $gone);
        $this->webhookSettlesThenRowIsDeleted($gone, $workspace);

        $this->runCron([$gone]);

        self::assertEqualsWithDelta(300.0, $this->storedAllocation($workspace), 0.0001, 'the webhook already released it');
    }

    /**
     * sync() of the item itself rolls back, clears the EntityManager and, the
     * row being gone, hands back its own detached copy (reloadAfterRollback):
     * settle() skips it, nothing is released.
     */
    public function testAnItemWhoseRowVanishedDuringItsOwnSyncReleasesNothing(): void
    {
        [$user, $workspace] = $this->workspaceWithCredits(400);
        $gone = $this->video($workspace, $user, '-2 hours', 'fal-gone');
        $this->save($user, $gone);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->expects(self::once())->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            $this->deleteRow($video);
            $this->em->clear();
            // As reloadAfterRollback(): the row cannot be found, the old copy goes back.
            return $this->em->find(VideoEntity::class, $video->getId()) ?? $video;
        });

        $this->runCron([$gone], $fal);

        self::assertEqualsWithDelta(400.0, $this->storedAllocation($workspace), 0.0001, 'nothing released');
    }

    private function deleteRow(AbstractLibraryItemEntity $item): void
    {
        $meta = $this->em->getClassMetadata(AbstractLibraryItemEntity::class);
        $this->em->getConnection()->executeStatement(
            sprintf('DELETE FROM %s WHERE hex(id) = ?', $meta->getTableName()),
            [strtoupper($item->getId()->getValue()->getHex()->toString())],
        );
    }

    /** Another process: the webhook releases the reservation and completes the row, then the row is deleted. */
    private function webhookSettlesThenRowIsDeleted(AbstractLibraryItemEntity $item, WorkspaceEntity $workspace): void
    {
        $ws = $this->em->getClassMetadata(WorkspaceEntity::class);
        $column = $ws->getColumnName('allocated.value');
        $this->em->getConnection()->executeStatement(
            sprintf('UPDATE %s SET %s = %s - 100 WHERE hex(id) = ?', $ws->getTableName(), $column, $column),
            [strtoupper($workspace->getId()->getValue()->getHex()->toString())],
        );
        $this->setStateInDatabase($item, State::COMPLETED);
        $this->deleteRow($item);
    }

    /**
     * @param list<AbstractLibraryItemEntity> $listed
     * @param bool $flushAtEnd cron.php flushes once after all the listeners
     */
    private function runCron(
        array $listed,
        ?QueueItemSynchronizer $fal = null,
        bool $flushAtEnd = false,
        bool $listFromDatabase = false,
    ): void {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(fn () => new \ArrayIterator(
            $listFromDatabase
                ? array_values(array_filter(
                    $listed,
                    fn (AbstractLibraryItemEntity $item) => State::from($this->storedStateValue($item))->isInFlight(),
                ))
                : $listed,
        ));

        (new EndFailedGenerations($dispatcher, $this->billing(), $this->em, $fal))(new CronEvent());
        if ($flushAtEnd) {
            $this->em->flush();
        }
    }

    /** The real billing rules, with the real credit ledger (row lock and reread of the workspace). */
    private function billing(?EntityManagerInterface $em = null): BillingService
    {
        $byok = $this->createMock(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturn(true);

        return new BillingService(
            new UsageWindowService(),
            $byok,
            $this->createMock(EventDispatcherInterface::class),
            ledger: new WorkspaceCreditLedger($em ?? $this->em),
        );
    }

    /** @return array{0:UserEntity,1:WorkspaceEntity} */
    private function workspaceWithCredits(int $allocated): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->allocate(new CreditCount($allocated));

        return [$user, $workspace];
    }

    private function video(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $age,
        ?string $falId,
        State $state = State::QUEUED,
    ): VideoEntity {
        $video = new VideoEntity($workspace, $user, new Model('fal-ai/kling-video'));
        $video->setState($state);
        $video->addMeta('reserved_credit', 100);
        if ($falId !== null) { $video->addMeta('falai_id', $falId); }
        $created = new \ReflectionProperty(AbstractLibraryItemEntity::class, 'createdAt');
        $created->setValue($video, new \DateTimeImmutable($age));

        return $video;
    }

    private function save(UserEntity $user, AbstractLibraryItemEntity ...$items): void
    {
        $this->em->persist($user);
        foreach ($items as $item) {
            $this->em->persist($item);
        }
        $this->em->flush();
    }

    /** Writes like a webhook in another process: straight to the database. */
    private function setStateInDatabase(AbstractLibraryItemEntity $item, State $state): void
    {
        $meta = $this->em->getClassMetadata(AbstractLibraryItemEntity::class);
        $this->em->getConnection()->executeStatement(
            sprintf('UPDATE %s SET %s = ? WHERE hex(id) = ?', $meta->getTableName(), $meta->getColumnName('state')),
            [$state->value, strtoupper($item->getId()->getValue()->getHex()->toString())],
        );
    }

    private function assertStoredState(State $expected, AbstractLibraryItemEntity $item, string $message = ''): void
    {
        self::assertSame($expected->value, $this->storedStateValue($item), $message);
    }

    private function storedStateValue(AbstractLibraryItemEntity $item): int
    {
        $meta = $this->em->getClassMetadata(AbstractLibraryItemEntity::class);

        return (int) $this->em->getConnection()->fetchOne(
            sprintf('SELECT %s FROM %s WHERE hex(id) = ?', $meta->getColumnName('state'), $meta->getTableName()),
            [strtoupper($item->getId()->getValue()->getHex()->toString())],
        );
    }

    private function storedAllocation(WorkspaceEntity $workspace): float
    {
        $meta = $this->em->getClassMetadata(WorkspaceEntity::class);

        return (float) $this->em->getConnection()->fetchOne(
            sprintf('SELECT %s FROM %s WHERE hex(id) = ?', $meta->getColumnName('allocated.value'), $meta->getTableName()),
            [strtoupper($workspace->getId()->getValue()->getHex()->toString())],
        );
    }
}
