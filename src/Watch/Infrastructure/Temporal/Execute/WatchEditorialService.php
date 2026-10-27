<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Throwable;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\Intelligence\WatchRunSummarizerInterface;
use Watch\Domain\Intelligence\WatchSignalEditorInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;

final class WatchEditorialService
{
    private const MAX_ARTICLES_PER_RUN = 8;

    public function __construct(
        private WatchStageContext $context,
        private WatchSignalRepositoryInterface $signals,
        private ?WatchRunSummarizerInterface $summarizer = null,
        private ?WatchSignalEditorInterface $editor = null,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
    ) {
    }

    public function enrich(
        WatchEntity $watch,
        WatchRunEntity $run,
        WatchSignalPersistenceResult $signals,
    ): array {
        // « Report every change »: the change itself, before → after, is the news. No AI writes
        // a title over it, and no credits go to it (trou n°14, 27/10).
        if ($watch->reportsEveryChange()) {
            return [];
        }

        return $this->mergeUsage(
            $this->editorialize($watch, $signals->editable),
            // A run where everything is already known still gets a briefing:
            // the reader opens the watch and finds a summary, not a blank.
            $this->summarize($watch, $run, $signals->retained !== [] ? $signals->retained : $signals->known),
        );
    }

    /**
     * @param list<array{
     *   0:CorroboratedWatchSignal,
     *   1:WatchSignalEntity
     * }> $editable
     * @return array<string,float|int>
     */
    private function editorialize(WatchEntity $watch, array $editable): array
    {
        if ($this->editor === null || $editable === []) {
            return [];
        }
        $requests = 0;
        $credits = 0.0;
        $editableBatch = array_slice($editable, 0, self::MAX_ARTICLES_PER_RUN);
        foreach ($editableBatch as [$signal, $entity]) {
            try {
                $article = $this->editor->editorialize(
                    $signal,
                    $watch->getTopic() ?? $watch->getName(),
                    $watch->getObjective(),
                    $this->model($watch),
                );
            } catch (Throwable) {
                continue;
            }
            $entity->publishArticle($article->toArray());
            ++$requests;
            $credits += $article->credits;
        }
        if ($requests === 0) {
            return [];
        }
        $this->signals->flush();

        return ['ai_requests' => $requests, 'ai_credits' => $credits];
    }

    /**
     * @param list<CorroboratedWatchSignal> $retained
     * @return array<string,float|int>
     */
    private function summarize(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $retained,
    ): array {
        if ($this->summarizer === null || $retained === []) {
            return [];
        }
        try {
            $result = $this->summarizer->summarize(
                $retained,
                $watch->getTopic() ?? $watch->getName(),
                $this->model($watch),
            );
        } catch (Throwable) {
            return [];
        }
        $run->summarize($result->summary, $result->followUps);
        $this->context->flushRuns();

        return ['ai_requests' => 1, 'ai_credits' => $result->credits];
    }

    /**
     * @param array<string,float|int> $total
     * @param array<string,float|int> $increment
     * @return array<string,float|int>
     */
    private function mergeUsage(array $total, array $increment): array
    {
        foreach ($increment as $key => $value) {
            $total[$key] = ($total[$key] ?? 0) + $value;
        }

        return $total;
    }

    private function model(WatchEntity $watch): Model
    {
        return new Model($this->utilityModel ?: 'openrouter/openai/gpt-6-luna');
    }
}
