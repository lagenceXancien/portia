<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionWaits;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\TaskNotices;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * Wakes the Agents whose wait fell due (lot 2 of « Processus par consigne », 14/11): its tasks were closed, or its
 * date came. The work is resumed in its own session with what happened. A work still in its turn is tried again in
 * two minutes; one stopped by hand is not woken; a resume that fails is said to the person who launched it.
 */
final class WakeWaitingAgents
{
    private const LATER = 120;

    public function __construct(
        private MissionStore $store,
        private MissionService $missions,
        private MissionAccess $access,
        private MissionWaits $waits,
        private ?\AgentWork\Application\MissionPlans $plans = null,
        private ?TaskNotices $notices = null,
        private ?WorkFolderRepositoryInterface $folders = null,
    ) {
    }

    public function __invoke(): void
    {
        foreach ($this->store->due(MissionWaits::KIND, 20) as $wait) {
            try {
                $this->wake($wait);
            } catch (Throwable $error) {
                error_log('agent wait ' . $wait['id'] . ': ' . $error->getMessage());
            }
        }
    }

    private function wake(array $wait): void
    {
        $lease = $this->store->claim($wait['id'], 300);
        if (!$lease) {
            return;
        }
        try {
            $wait = $this->store->get($wait['id']);
            $mission = $this->store->get((string) $wait['payload']['mission_id']);
            if (in_array($mission['status'], ['failed', 'cancelled'], true)) {
                $this->close($wait, 'done', 'work_stopped');
                return;
            }
            if ($mission['status'] !== 'succeeded') {
                // Still in its turn (it waits, then says so): woken once the turn ends.
                $wait['next_at'] = time() + self::LATER;
                $this->store->save($wait);
                return;
            }
            [$workspace, $user] = $this->access->identities($mission);
            // Its cap reached, a run is not woken (lot 4): the person decides whether to go on.
            $budget = MissionWaits::budget($mission);
            if ($budget['used'] >= $budget['cap']) {
                $this->close($wait, 'failed', 'run_budget_reached');
                $this->tell($wait, $user, 'run_budget_reached');
                return;
            }
            try {
                $this->missions->resume($mission, $workspace, $user, [
                    'confirm_context' => true,
                    'prompt' => (string) ($mission['payload']['prompt'] ?? ''),
                    // Woken from the state of its plan, not from the whole conversation (lot 3).
                    'remark' => $this->waits->report($wait) . ($this->plans?->summary((string) $mission['id'], $mission['workspace_id']) ?? ''),
                    'wake' => true,
                    'sources' => $mission['payload']['sources'] ?? [],
                    'connections' => $mission['payload']['configuration']['connections'] ?? [],
                ], 'wake:' . $wait['id']);
            } catch (MissionException $error) {
                if (in_array($error->reason, ['mission_busy', 'stop_before_new_attempt', 'concurrent_update_retry'], true)) {
                    $wait['next_at'] = time() + self::LATER;
                    $this->store->save($wait);
                    return;
                }
                $this->close($wait, 'failed', $error->reason);
                $this->tell($wait, $user, $error->reason);
                return;
            }
            $this->close($wait, 'done', $wait['payload']['reason'] ?? 'date');
        } finally {
            $this->store->release($wait['id'], $lease);
        }
    }

    private function close(array $wait, string $status, string $why): void
    {
        $wait = $this->store->get($wait['id']);
        $wait['status'] = $status;
        $wait['payload']['woken'] = $why;
        $this->store->save($wait);
    }

    /** The person who launched the work learns that the Agent could not pick it up again. */
    private function tell(array $wait, \User\Domain\Entities\UserEntity $user, string $reason): void
    {
        try {
            $folder = $this->folders?->ofId(new Id((string) $wait['payload']['folder_id']));
        } catch (Throwable) {
            return;
        }
        if ($folder === null || $this->notices === null) {
            return;
        }
        $agent = (string) $wait['payload']['agent'];
        $this->notices->notice($user, $folder, 'agent', static fn (): string => $reason === 'run_budget_reached'
            ? __('The Agent “:agent” reached the credits it may spend on this work: it does not resume on its own. Open the work to decide what comes next.', [':agent' => $agent])
            : __('The Agent “:agent” could not resume its work (:reason). Open it to resume it by hand.', [':agent' => $agent, ':reason' => $reason]));
    }
}
