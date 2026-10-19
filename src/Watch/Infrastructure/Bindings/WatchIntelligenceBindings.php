<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Watch\Domain\Intelligence\WatchRunSummarizerInterface;
use Watch\Domain\Intelligence\WatchSignalEditorInterface;
use Watch\Domain\Intelligence\WatchSignalExtractorInterface;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchRunSummarizer;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchSignalEditor;
use Watch\Infrastructure\Intelligence\AiServiceFactoryWatchSignalExtractor;

final class WatchIntelligenceBindings implements WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $app
            ->set(
                WatchSignalExtractorInterface::class,
                AiServiceFactoryWatchSignalExtractor::class,
            )
            ->set(
                WatchRunSummarizerInterface::class,
                AiServiceFactoryWatchRunSummarizer::class,
            )
            ->set(
                WatchSignalEditorInterface::class,
                AiServiceFactoryWatchSignalEditor::class,
            );
    }
}
