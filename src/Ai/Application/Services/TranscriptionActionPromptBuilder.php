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
%s
PROMPT;

        return trim(sprintf(
            $template,
            $transcription->getTitle()->value ?? 'Untitled transcription',
            $action->value,
            $action->promptTask(),
            $captureContext !== '' ? $captureContext : 'None.',
            $this->context->transcription($transcription),
            $this->languageReminder($transcription, $action)
        ));
    }

    /**
     * Meetings separated by voice come back without a language, and these
     * instructions are in English: the model then sometimes follows them
     * rather than the meeting. The last word goes to the meeting (30/10).
     */
    private function languageReminder(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $own = [TranscriptionWorkspaceAction::MEETING_REPORT, TranscriptionWorkspaceAction::CLEAN_TEXT];
        if (!in_array($action, $own, true)) {
            return '';
        }

        $content = $transcription->getContent();
        $spoken = $content->language ? 'Language spoken: ' . $content->language . '. ' : '';

        return sprintf(
            "\n%sThe people speak the language of this excerpt: « %s ». "
            . 'Write every word, headings included, in that language, never in the language of these instructions.',
            $spoken,
            mb_substr(trim($content->text), 0, 200)
        );
    }

    public function title(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $title = trim((string) ($transcription->getTitle()->value ?? 'Untitled transcription'));
        return sprintf('%s - %s', $action->label(), $title);
    }
}
