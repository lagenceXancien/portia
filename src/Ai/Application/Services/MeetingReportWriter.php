<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Writes a meeting's one shared report, once (29/10). See MeetingReportService. */
final class MeetingReportWriter
{
    public function __construct(
        private MeetingReportService $reports,
        private TranscriptionAiGenerator $generator,
        private TranscriptionActionPromptBuilder $prompts,
        private TranscriptionActionDocumentFactory $factory,
        private TranscriptionActionDocumentWriter $writer,
        private EditorDocumentFormatter $formatter,
    ) {
    }

    /** The report asked for: written if there is none, again if so asked. */
    public function ensure(
        ?DocumentEntity $report,
        TranscriptionEntity $meeting,
        WorkspaceEntity $workspace,
        bool $again,
    ): ?DocumentEntity {
        if ($report !== null) {
            return $again ? $this->rewrite($report, $meeting, $workspace) : $report;
        }

        // A private-mode meeting leaves no shared report behind.
        return $meeting->isTemporary() ? null : $this->write($meeting, $workspace);
    }

    private function write(TranscriptionEntity $meeting, WorkspaceEntity $workspace): DocumentEntity
    {
        $generation = $this->generate($meeting, $workspace);
        [$text, $suggestions] = self::splitSuggestions($generation->text);

        $report = $this->factory->create(
            $meeting,
            TranscriptionWorkspaceAction::MEETING_REPORT,
            $workspace,
            $meeting->getUser(),
            new TranscriptionGenerationResult($generation->model, $text, $generation->cost),
        );
        $report->setExternalId($this->reports->externalId($meeting));
        $report->setWorkFolder($meeting->getWorkFolder());
        $report->setVisibility($meeting->getVisibility());
        $report->addMeta(MeetingReportService::META, (string) $meeting->getId());
        $report->addMeta(MeetingReportService::LABELS, $this->reports->labels($meeting));

        $this->suggest($meeting, $suggestions);

        $this->writer->save($report, $workspace, $generation);

        return $report;
    }

    /** The same report written again, the people's edits replaced: the page asks first (30/10). */
    private function rewrite(
        DocumentEntity $report,
        TranscriptionEntity $meeting,
        WorkspaceEntity $workspace,
    ): DocumentEntity {
        $generation = $this->generate($meeting, $workspace);
        [$text, $suggestions] = self::splitSuggestions($generation->text);

        $report->setContent(new Content($text));
        $report->setEditorValue($this->formatter->markdownToEditorValue($text));
        $report->addMeta(MeetingReportService::LABELS, $this->reports->labels($meeting));
        $this->suggest($meeting, $suggestions);

        $this->writer->charge($workspace, $generation);

        return $report;
    }

    private function generate(TranscriptionEntity $meeting, WorkspaceEntity $workspace): TranscriptionGenerationResult
    {
        return $this->generator->generate(
            $workspace,
            $this->prompts->build($meeting, TranscriptionWorkspaceAction::MEETING_REPORT),
            0.3,
            'The AI provider returned an empty meeting report.',
        );
    }

    /** Suggestions only for the voices nobody named yet. */
    private function suggest(TranscriptionEntity $meeting, array $suggestions): void
    {
        $names = is_array($meeting->getMeta('speakers')) ? $meeting->getMeta('speakers') : [];
        $meeting->addMeta('speaker_suggestions', array_diff_key($suggestions, array_filter($names)));
    }

    /**
     * The report without its closing list of heard first names, and that list:
     * A => {name, at}.
     *
     * @return array{0:string,1:array<string,array{name:string,at:string}>}
     */
    private static function splitSuggestions(string $text): array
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
}
