<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use Ai\Domain\ValueObjects\Model;

interface WatchSignalExtractorInterface
{
    public function extract(WatchAnalysisRequest $request, Model $model): WatchAnalysisResult;
}
