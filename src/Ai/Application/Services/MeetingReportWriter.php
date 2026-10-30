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
        [$text, $suggestions, $actions] = $this->split($generation->text, $meeting);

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
        $report->addMeta(MeetingReportService::ACTIONS, $actions);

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
        [$text, $suggestions, $actions] = $this->split($generation->text, $meeting);

        $report->setContent(new Content($text));
        $report->setEditorValue($this->formatter->markdownToEditorValue($text));
        $report->addMeta(MeetingReportService::LABELS, $this->reports->labels($meeting));
        $report->addMeta(MeetingReportService::ACTIONS, $actions);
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
     * The report without its closing lists, and those lists: the first names
     * heard, A => {name, at}, and the actions.
     *
     * @return array{0:string,1:array<string,array{name:string,at:string}>,2:list<array<string,?string>>}
     */
    private function split(string $text, TranscriptionEntity $meeting): array
    {
        $heard = self::take($text, 'speakers');
        $actions = self::take($text, 'actions');

        return [trim($text), self::suggestions($heard), $this->actions($actions, $meeting)];
    }

    /** Takes a closing comment out of the text, and gives what it held. */
    private static function take(string &$text, string $name): array
    {
        if (preg_match('/<!--\s*' . $name . ':\s*(.*?)\s*-->/s', $text, $match) !== 1) {
            return [];
        }
        $text = str_replace($match[0], '', $text);

        return (array) json_decode($match[1], true);
    }

    private static function suggestions(array $heard): array
    {
        $found = [];
        foreach ($heard as $voice => $person) {
            $name = is_array($person) ? trim((string) ($person['name'] ?? '')) : '';
            if ($name !== '' && mb_strlen((string) $voice) <= 16) {
                $found[(string) $voice] = [
                    'name' => mb_substr($name, 0, 60),
                    'at' => mb_substr(trim((string) ($person['at'] ?? '')), 0, 8),
                ];
            }
        }

        return $found;
    }

    /** The key follows the title, so that a task stays on its action when the report is written again. */
    private function actions(array $listed, TranscriptionEntity $meeting): array
    {
        $labels = $this->reports->labels($meeting);
        $actions = [];
        foreach ($listed as $action) {
            $title = is_array($action) ? mb_substr(trim((string) ($action['title'] ?? '')), 0, 255) : '';
            if ($title === '') {
                continue;
            }

            $due = (string) ($action['due'] ?? '');
            $actions[] = [
                'key' => substr(md5(mb_strtolower($title)), 0, 12),
                'title' => $title,
                'voice' => array_search($action['who'] ?? null, $labels, true) ?: null,
                'due' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : null,
                'at' => mb_substr(trim((string) ($action['at'] ?? '')), 0, 8),
            ];
        }

        return $actions;
    }
}
