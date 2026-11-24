<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;

final class TranscriptionActionPromptBuilder
{
    private const SLICE = <<<'TASK'
    This is ten minutes of a longer meeting. List EVERY subject discussed, even briefly.
    One bullet per point: a short factual phrase ending with the time it starts, in square brackets, as written below.
    Under it, two to four sub-bullets with the concrete facts: who, what, figures, reasons, what was decided
    or left open.
    Then a line ACTIONS and one line per task, commitment or follow-up someone takes on or is asked to do, the small
    ones too: who | short title starting with a verb | due date if said | time.
    Write only what is said. Refer to a voice exactly as written below.
    TASK;

    private const ASSEMBLE = <<<'TASK'
    You receive the notes taken on a meeting, slice by slice, in order. Assemble them into one document.
    Regroup the points by subject across the whole meeting, whatever their time: four to eight themes.
    A theme's heading names the subject and holds no time. A subject that came back several times stays under one theme.
    Keep every point and every action with their times: merge only true duplicates, never summarise or drop one.
    TASK;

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

    /** The notes on ten minutes of a long meeting (31/10). */
    public function slice(string $lines): string
    {
        return sprintf(
            "%s\n\nMeeting excerpt:\n%s\n\nThe people speak the language of this excerpt: « %s ». "
            . 'Write every word in that language, never in the language of these instructions.',
            self::SLICE,
            $lines,
            mb_substr(str_replace("\n", ' ', $lines), 0, 240)
        );
    }

    /**
     * The report, from the notes taken slice by slice.
     *
     * @param list<string> $notes
     */
    public function assemble(TranscriptionEntity $meeting, array $notes): string
    {
        return sprintf(
            "%s\n\nTask:\n%s\n\nNotes:\n<<<NOTES\n%s\nNOTES>>>\n%s",
            self::ASSEMBLE,
            TranscriptionWorkspaceAction::MEETING_REPORT->promptTask(),
            implode("\n\n---\n\n", $notes),
            trim($this->languageReminder($meeting, TranscriptionWorkspaceAction::MEETING_REPORT, false))
        );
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
