<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Doctrine\ORM\EntityManagerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One report per meeting, shared with everyone who sees the meeting (29/10):
 * owned by the meeting's owner, filed with it, and read with the meeting's
 * rights (LibraryItemAccessControl follows META to the meeting).
 */
final class MeetingReportService
{
    /** On the report: the id of the meeting whose rights it follows. */
    public const META = 'meeting_report_of';

    /** On the report: how each voice was written in it, A => "Speaker A". */
    private const LABELS = 'speaker_labels';

    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private TranscriptionAiGenerator $generator,
        private TranscriptionActionPromptBuilder $prompts,
        private TranscriptionActionDocumentFactory $factory,
        private TranscriptionActionDocumentWriter $writer,
        private EditorDocumentFormatter $formatter,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(TranscriptionEntity $meeting): ?DocumentEntity
    {
        try {
            $report = $this->items->ofExternalId(self::externalId($meeting));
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

    public function create(TranscriptionEntity $meeting, WorkspaceEntity $workspace): DocumentEntity
    {
        $action = TranscriptionWorkspaceAction::MEETING_REPORT;
        $generation = $this->generator->generate(
            $workspace,
            $this->prompts->build($meeting, $action),
            0.3,
            'The AI provider returned an empty meeting report.',
        );
        [$text, $suggestions] = self::splitSuggestions($generation->text);

        $report = $this->factory->create(
            $meeting,
            $action,
            $workspace,
            $meeting->getUser(),
            new TranscriptionGenerationResult($generation->model, $text, $generation->cost),
        );
        $report->setExternalId(self::externalId($meeting));
        $report->setWorkFolder($meeting->getWorkFolder());
        $report->setVisibility($meeting->getVisibility());
        $report->addMeta(self::META, (string) $meeting->getId());
        $report->addMeta(self::LABELS, self::labels($meeting));
        $meeting->addMeta('speaker_suggestions', self::unnamed($meeting, $suggestions));

        $this->writer->save($report, $workspace, $generation);

        return $report;
    }

    /** The report as text to show on the meeting's page. */
    public function markdown(DocumentEntity $report): string
    {
        return $this->formatter->editorValueToMarkdown(
            $this->formatter->ensureEditorValue($report->getEditorValue(), $report->getContent()->value ?? '')
        );
    }

    public static function externalId(TranscriptionEntity $meeting): ExternalId
    {
        return new ExternalId(sprintf('editor:transcription:%s:report', $meeting->getId()));
    }

    /**
     * The report without its closing list of heard first names, and that list:
     * A => {name, at}.
     *
     * @return array{0:string,1:array<string,array{name:string,at:string}>}
     */
    public static function splitSuggestions(string $text): array
    {
        $found = [];
        if (preg_match('/<!--\s*speakers:\s*(\{.*?\})\s*-->/s', $text, $match) === 1) {
            $text = str_replace($match[0], '', $text);
            foreach ((array) json_decode($match[1], true) as $voice => $heard) {
                $name = is_array($heard) ? trim((string) ($heard['name'] ?? '')) : '';
                if ($name !== '' && mb_strlen((string) $voice) <= 16) {
                    $found[(string) $voice] = [
                        'name' => mb_substr($name, 0, 60),
                        'at' => mb_substr(trim((string) ($heard['at'] ?? '')), 0, 8),
                    ];
                }
            }
        }

        return [trim($text), $found];
    }

    /**
     * How each voice reads in the report: its name, or « Speaker A » as the
     * transcription gives it to the model.
     *
     * @return array<string,string>
     */
    public static function labels(TranscriptionEntity $meeting): array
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

    /** Suggestions only for the voices nobody named yet. */
    private static function unnamed(TranscriptionEntity $meeting, array $suggestions): array
    {
        $names = is_array($meeting->getMeta('speakers')) ? $meeting->getMeta('speakers') : [];

        return array_diff_key($suggestions, array_filter($names));
    }

    private function rename(DocumentEntity $report, TranscriptionEntity $meeting): bool
    {
        $before = is_array($report->getMeta(self::LABELS)) ? $report->getMeta(self::LABELS) : [];
        $after = self::labels($meeting);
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
                $text = (string) preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($old, '/') . '(?![\p{L}\p{N}])/u', $new, $text);
            }

            return $text;
        };

        $value = $this->formatter->ensureEditorValue($report->getEditorValue(), $report->getContent()->value ?? '');
        array_walk_recursive($value, static function (mixed &$leaf, mixed $key) use ($replace): void {
            if ($key === 'text' && is_string($leaf)) {
                $leaf = $replace($leaf);
            }
        });
        $report->setEditorValue($value);
        $report->setContent(new Content($replace((string) ($report->getContent()->value ?? ''))));
        $report->addMeta(self::LABELS, $after);

        return true;
    }
}
