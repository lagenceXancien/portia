<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Temporal;
use AgentWork\Application\MissionRunner;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Services\ProcessRuns;
use Shared\Infrastructure\I18n\LocaleTranslator;
final class MissionActivity implements MissionActivityInterface
{
    public function __construct(
        private MissionRunner $runner,
        private EntityManagerInterface $em,
        private MissionStore $store,
        private ProcessRuns $processes,
        private LocaleTranslator $locales,
    ) {
    }

    public function tick(string $runId): bool
    {
        $this->freshConnection();
        $this->em->clear();
        try { return $this->runner->tick($runId); } finally { $this->em->clear(); }
    }

    public function pace(string $runId, int $pollSeconds): int
    {
        $isOver = $this->tick($runId);
        $run = $this->store->get($runId);
        if ($isOver) {
            $this->followOn($run['parent_id']);
            return 0;
        }
        $mission = $this->store->get($run['parent_id']);
        return self::delayFor(
            (string) ($mission['status'] ?? ''),
            $pollSeconds,
            time() - (int) ($mission['payload']['waiting_since'] ?? 0),
            (int) ($mission['payload']['repeated_error']['count'] ?? 0),
        );
    }

    /**
     * The process this work was a step of goes on at once (30/12): it waited for the cron, up to a minute at each
     * Agent. Whatever happens here, the work is over: a process left behind is taken by the cron.
     */
    private function followOn(string $missionId): void
    {
        try {
            $mission = $this->store->get($missionId);
            $this->locales->within(null, fn () => $this->processes->missionEnded($mission));
        } catch (\Throwable $error) {
            error_log('process after mission ' . $missionId . ': ' . $error->getMessage());
        } finally {
            $this->em->clear();
        }
    }

    /**
     * The worker lives for days. On the VPS (04/10) MySQL dropped its idle
     * connection overnight while Doctrine still counted a transaction open:
     * from 08:30 every tick failed (« SAVEPOINT DOCTRINE_2 does not exist »,
     * 1 434 times) until the worker was restarted. Start each tick on a
     * connection that answers and holds no transaction left behind.
     */
    private function freshConnection(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->close();
            return;
        }
        try {
            $connection->executeQuery('SELECT 1');
        } catch (\Throwable) {
            $connection->close();
        }
    }

    /**
     * A job waiting for credits can wait for days; one waiting for a person
     * must still pick up the answer quickly (recette 26/09: jobs parked since
     * the day before, polled every 5 s, saturated the worker). Just stopped by its
     * budget, someone is likely in front of it: 15 minutes at full pace (audit 22/12,
     * 45 s « waiting for its turn » after the credits were added). A gesture of the
     * person's wakes it at once (MissionWorkflowLauncher); this is the fallback.
     * An engine that $missed several calls in a row is asked less and less often, once a minute at worst.
     */
    public static function delayFor(
        string $status,
        int $pollSeconds,
        int $waited = PHP_INT_MAX,
        int $missed = 0,
    ): int {
        $poll = max(1, $pollSeconds);
        return max(min(60, $missed * $poll), match ($status) {
            'waiting_budget' => $waited < 900 ? $poll : max(60, $poll),
            'paused' => max(60, $poll),
            'waiting_user', 'waiting_approval' => max(10, $poll),
            default => $poll,
        });
    }
}
