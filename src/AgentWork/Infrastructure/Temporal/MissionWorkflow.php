<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Temporal;
use Temporal\Workflow;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
final class MissionWorkflow implements MissionWorkflowInterface
{
    private bool $awake = false;

    public function wake(): void
    {
        $this->awake = true;
    }

    public function run(string $runId, int $pollSeconds): \Generator
    {
        // A pass lost with its worker (reload, crash) was only noticed after 5 minutes (27/09): a Claude pass
        // beats at every provider call, so 60 s of silence means it is gone. Passes last 19 s at p99.
        $activity = Workflow::newActivityStub(MissionActivityInterface::class,
            ActivityOptions::new()->withStartToCloseTimeout('5 minutes')->withHeartbeatTimeout('60 seconds')
                ->withRetryOptions(RetryOptions::new()->withMaximumAttempts(3)));
        // Recette 26/09: parked jobs polled every 5 s grew histories of 3,000 to
        // 4,700 events; each replay took over 10 s and starved the others.
        // Version 1 waits longer while a job waits, and starts a fresh history
        // every 60 passes. Workflows already running replay the old loop.
        // Version 2 cuts the wait short when someone acts (wake).
        $paced = yield Workflow::getVersion('paced-ticks', Workflow::DEFAULT_VERSION, 2);
        if ($paced >= 1) {
            for ($i = 0; $i < 60; ++$i) {
                // Said before the pass: what comes while it runs calls for another one.
                $this->awake = false;
                $wait = yield $activity->pace($runId, $pollSeconds);
                if ($wait <= 0) { return true; }
                yield $paced === 1
                    ? Workflow::timer($wait) : Workflow::awaitWithTimeout($wait, fn (): bool => $this->awake);
            }
        } else {
            for ($i = 0; $i < 500; ++$i) {
                if (yield $activity->tick($runId)) { return true; }
                yield Workflow::timer(max(1, $pollSeconds));
            }
        }
        return yield Workflow::continueAsNew('Avatawork.Missions.RunV1', [$runId, $pollSeconds]);
    }
}
