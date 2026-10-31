<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Billing\Domain\ValueObjects\CreditCount;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Asks for a meeting's report (31/10). In one go a model summarises a long
 * meeting: 6 actions for 47 minutes, where notes taken ten minutes at a time,
 * then assembled by theme, keep 12 actions and every subject.
 */
final class MeetingReportComposer
{
    private const EMPTY = 'The AI provider returned an empty meeting report.';

    public function __construct(
        private TranscriptionAiGenerator $generator,
        private TranscriptionActionPromptBuilder $prompts,
        private TranscriptionContentContextBuilder $context,
    ) {
    }

    public function compose(TranscriptionEntity $meeting, WorkspaceEntity $workspace): TranscriptionGenerationResult
    {
        $slices = $this->context->slices($meeting);
        if (count($slices) < 2) {
            $whole = $this->prompts->build($meeting, TranscriptionWorkspaceAction::MEETING_REPORT);

            return $this->ask($workspace, $whole);
        }

        $notes = [];
        $cost = 0.0;
        foreach ($slices as $slice) {
            $note = $this->ask($workspace, $this->prompts->slice($slice));
            $notes[] = $note->text;
            $cost += (float) $note->cost->value;
        }

        $report = $this->ask($workspace, $this->prompts->assemble($meeting, $notes));

        return new TranscriptionGenerationResult(
            $report->model,
            $report->text,
            new CreditCount($cost + (float) $report->cost->value),
        );
    }

    private function ask(WorkspaceEntity $workspace, string $prompt): TranscriptionGenerationResult
    {
        return $this->generator->generate($workspace, $prompt, 0.2, self::EMPTY);
    }
}
