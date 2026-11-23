<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Generator;
use Temporal\Activity\ActivityOptions;
use Temporal\Common\RetryOptions;
use Temporal\Workflow;
use Shared\Infrastructure\Temporal\TemporalWorkflowRuntime;

final class SharePointImportWorkflow implements SharePointImportWorkflowInterface
{
    /** @var SharePointImportActivityInterface Temporal supplies a dynamic activity proxy. */
    private object $activities;

    public function __construct(?SharePointImportActivityInterface $activities = null, ?TemporalWorkflowRuntime $runtime = null)
    {
        $this->activities = $activities ?? ($runtime ?? new TemporalWorkflowRuntime())->activityStub(
            SharePointImportActivityInterface::class,
            ActivityOptions::new()
                ->withScheduleToCloseTimeout('2 hours')
                ->withStartToCloseTimeout('20 minutes')
                // File transfer/extraction are synchronous and cannot emit
                // periodic activity heartbeats yet. The start-to-close timeout
                // bounds execution without expiring healthy long imports.
                ->withRetryOptions(RetryOptions::new()->withInitialInterval('5 seconds')->withBackoffCoefficient(2.0)->withMaximumInterval('2 minutes')->withMaximumAttempts(5)),
        );
    }

    public function run(SharePointImportWorkflowInput $input): Generator
    {
        while (true) {
            /** @var SharePointImportWorkflowResult $result */
            $result = yield $this->activities->process($input);
            if ($result->isTerminal()) return $result;
            // A fixed timer keeps workflow replay deterministic. Provider-specific
            // retry delays remain persisted on the import job and are rechecked by
            // the activity before another external call is made.
            yield Workflow::timer(30 + (hexdec(substr(hash('sha256', $input->importId), 0, 2)) % 15));
        }
    }
}
