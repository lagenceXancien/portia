<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;

final class TranscriptionActionPromptBuilder
{
    /** A meeting's follow-up email starts from its shared report (30/10), given in place of the transcription. */
    private const FROM_REPORT = <<<'TASK'
    The text given below as the transcription is the meeting's report, with the names the team confirmed.
    Write a practical follow-up email based only on this report, in the language of the meeting.
    Give the subject line first, then the body, both labelled in that language.
    Leave out the times in square brackets. Keep to the decisions and actions that matter to the recipients.
    If the recipient or the sender is unclear, stay generic. Invent no name, deadline, offer or commitment.
    TASK;

    public function __construct(
        private TranscriptionContentContextBuilder $context,
    ) {
    }

    public function build(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        ?string $report = null,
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
            $report === null ? $action->promptTask() : self::FROM_REPORT,
            $captureContext !== '' ? $captureContext : 'None.',
            $report ?? $this->context->transcription($transcription, $this->limit($action)),
            $this->languageReminder($transcription, $action, $report !== null)
        ));
    }

    private function limit(TranscriptionWorkspaceAction $action): int
    {
        return $action === TranscriptionWorkspaceAction::MEETING_REPORT
            ? TranscriptionContentContextBuilder::WHOLE_MEETING
            : 35000;
    }

    /**
     * Meetings separated by voice come back without a language, and these
     * instructions are in English: the model then sometimes follows them
     * rather than the meeting. The last word goes to the meeting (30/10).
     */
    private function languageReminder(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        bool $fromReport,
    ): string {
        $own = [TranscriptionWorkspaceAction::MEETING_REPORT, TranscriptionWorkspaceAction::CLEAN_TEXT];
        if (!$fromReport && !in_array($action, $own, true)) {
            return '';
        }

        $content = $transcription->getContent();
        $spoken = $content->language ? 'Language spoken: ' . $content->language . '. ' : '';

        return sprintf(
            "\nThe meeting took place on %s. %sThe people speak the language of this excerpt: « %s ». "
            . 'Write every word, headings included, in that language, never in the language of these instructions.',
            $transcription->getCreatedAt()->format('Y-m-d'),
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
