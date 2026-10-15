<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use Ai\Domain\ValueObjects\Model;

interface WatchSignalEditorInterface
{
    /**
     * Writes the article for one verified signal.
     *
     * @param string $topic subject of the watch
     * @param null|string $objective what the reader expects from this watch,
     *        in their own words; without it the piece stays generic
     */
    public function editorialize(
        CorroboratedWatchSignal $signal,
        string $topic,
        ?string $objective,
        Model $model,
        string $language = 'fr',
    ): WatchSignalArticle;
}
