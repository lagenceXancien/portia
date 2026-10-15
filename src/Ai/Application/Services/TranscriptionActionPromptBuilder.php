<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;

final class TranscriptionActionPromptBuilder
{
    public function __construct(
        private TranscriptionContentContextBuilder $context,
    ) {
    }

    public function build(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $captureContext = $this->context->liveCapture($transcription);
        $template = <<<'PROMPT'
You are Avatawork's transcription workspace assistant.

Output contract:
- Return only final Markdown.
- Keep the same language as the transcription unless the task explicitly requires another language.
- Use only facts present in the transcription.
- Do not invent names, dates, commitments, owners, or numbers.
- Mention timestamps when they help verify a claim.
- Live capture notes and markers are attention cues.
- Every factual claim must remain verifiable in the transcription.

Document title: %s
Action: %s
Task:
%s

Live capture context:
%s

Transcription:
<<<TRANSCRIPTION
%s
TRANSCRIPTION>>>
PROMPT;

        return trim(sprintf(
            $template,
            $transcription->getTitle()->value ?? 'Untitled transcription',
            $action->value,
            $action->promptTask(),
            $captureContext !== '' ? $captureContext : 'None.',
            $this->context->transcription($transcription)
        ));
    }

    public function title(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $title = trim((string) ($transcription->getTitle()->value ?? 'Untitled transcription'));
        return sprintf('%s - %s', $action->label(), $title);
    }
}
