<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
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
        private MeetingReportParser $parser = new MeetingReportParser(),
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
        $written = $this->parser->parse($generation->text, $this->reports->labels($meeting));

        $report = $this->factory->create(
            $meeting,
            TranscriptionWorkspaceAction::MEETING_REPORT,
            $workspace,
            $meeting->getUser(),
            new TranscriptionGenerationResult($generation->model, $written['text'], $generation->cost),
        );
        $report->setExternalId($this->reports->externalId($meeting));
        $report->setWorkFolder($meeting->getWorkFolder());
        $report->setVisibility($meeting->getVisibility());
        $report->addMeta(MeetingReportService::META, (string) $meeting->getId());
        $this->keep($report, $meeting, $written);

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
        $written = $this->parser->parse($generation->text, $this->reports->labels($meeting));

        $this->reports->replaceText($report, $written['text']);
        $this->keep($report, $meeting, $written);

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

    /** What the page needs of the report; suggestions only for the voices nobody named yet. */
    private function keep(DocumentEntity $report, TranscriptionEntity $meeting, array $written): void
    {
        $report->addMeta(MeetingReportService::LABELS, $this->reports->labels($meeting));
        $report->addMeta(MeetingReportService::ACTIONS, $written['actions']);
        $report->addMeta(MeetingReportService::ACTIONS_HEADING, $written['heading']);

        $names = is_array($meeting->getMeta('speakers')) ? $meeting->getMeta('speakers') : [];
        $meeting->addMeta('speaker_suggestions', array_diff_key($written['suggestions'], array_filter($names)));
    }
}
