<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One report per meeting, shared with everyone who sees the meeting (29/10):
 * owned by the meeting's owner, filed with it, and decided with the meeting's
 * rights (AccessDecisionService follows META to the meeting).
 * MeetingReportWriter writes it; this reads it and keeps its names current.
 */
final class MeetingReportService
{
    /** On the report: the id of the meeting whose rights it follows. */
    public const META = 'meeting_report_of';

    /** On the report: how each voice was written in it, A => "Speaker A". */
    public const LABELS = 'speaker_labels';

    /** On the report: its actions, {key, title, voice, who, due, at, details} (lot 3, 30/10). */
    public const ACTIONS = 'actions';

    /** On the report: the heading of its closing list of actions, in the meeting's language. */
    public const ACTIONS_HEADING = 'actions_heading';

    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private EditorDocumentFormatter $formatter,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The meeting of this workspace with this id, if there is one. */
    public function meeting(string $meetingId, WorkspaceEntity $workspace): ?TranscriptionEntity
    {
        try {
            $item = $this->items->ofId(new Id($meetingId));
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        return $item instanceof TranscriptionEntity && $item->getWorkspace()->getId()->equals($workspace->getId())
            ? $item
            : null;
    }

    public function find(TranscriptionEntity $meeting): ?DocumentEntity
    {
        try {
            $report = $this->items->ofExternalId($this->externalId($meeting));
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        if (!$report instanceof DocumentEntity) {
            return null;
        }

        // Renamed voices are renamed in the report too, without writing it again.
        if ($this->rename($report, $meeting)) {
            $this->entityManager->flush();
        }

        return $report;
    }

    public function replaceText(DocumentEntity $report, string $text): void
    {
        $report->setContent(new Content($text));
        $report->setEditorValue($this->formatter->markdownToEditorValue($text));
    }

    /** The report as text to show on the meeting's page. */
    public function markdown(DocumentEntity $report): string
    {
        return $this->formatter->editorValueToMarkdown(
            $this->formatter->ensureEditorValue($report->getEditorValue(), $report->getContent()->value ?? '')
        );
    }

    public function externalId(TranscriptionEntity $meeting): ExternalId
    {
        return new ExternalId(sprintf('editor:transcription:%s:report', $meeting->getId()));
    }

    /**
     * How each voice reads in the report: its name, or « Speaker A » as the
     * transcription gives it to the model.
     *
     * @return array<string,string>
     */
    public function labels(TranscriptionEntity $meeting): array
    {
        $names = is_array($meeting->getMeta('speakers')) ? $meeting->getMeta('speakers') : [];
        $labels = [];
        foreach ($meeting->getContent()->segments as $segment) {
            $voice = trim((string) ($segment['speaker'] ?? ''));
            if ($voice !== '') {
                $labels[$voice] = trim((string) ($names[$voice] ?? '')) ?: 'Speaker ' . $voice;
            }
        }

        return $labels;
    }

    private function rename(DocumentEntity $report, TranscriptionEntity $meeting): bool
    {
        $before = is_array($report->getMeta(self::LABELS)) ? $report->getMeta(self::LABELS) : [];
        $after = $this->labels($meeting);
        $changes = [];
        foreach ($after as $voice => $label) {
            $old = (string) ($before[$voice] ?? '');
            if ($old !== '' && $old !== $label) {
                $changes[$old] = $label;
            }
        }

        if ($changes === []) {
            return false;
        }

        // ponytail: whole-word replacement of the old label; a name that is
        // part of another speaker's longer name would be replaced too.
        $replace = static function (string $text) use ($changes): string {
            foreach ($changes as $old => $new) {
                $word = '/(?<![\p{L}\p{N}])' . preg_quote($old, '/') . '(?![\p{L}\p{N}])/u';
                $text = (string) preg_replace($word, $new, $text);
            }

            return $text;
        };

        $value = $this->formatter->ensureEditorValue($report->getEditorValue(), $report->getContent()->value ?? '');
        $report->setEditorValue(self::renamed($value, $replace));
        $report->addMeta(self::ACTIONS, self::renamed($report->getMeta(self::ACTIONS), $replace));
        $report->setContent(new Content($replace((string) ($report->getContent()->value ?? ''))));
        $report->addMeta(self::LABELS, $after);

        return true;
    }

    /** Paragraphs keep their text under « text », list items under a number. */
    private static function renamed(mixed $value, callable $replace): mixed
    {
        if (is_array($value)) {
            array_walk_recursive($value, static function (mixed &$leaf, mixed $key) use ($replace): void {
                if (is_string($leaf) && !in_array($key, ['id', 'type', 'key', 'voice', 'due', 'at'], true)) {
                    $leaf = $replace($leaf);
                }
            });
        }

        return $value;
    }
}
