<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use InvalidArgumentException;

final readonly class WatchAnalysisRequest
{
    public function __construct(
        public string $topic,
        public string $url,
        public NormalizedWatchContent $document,
        public string $language = 'fr',
    ) {
        if (trim($this->url) === '' || trim($this->document->text) === '') {
            throw new InvalidArgumentException('Watch analysis requires a URL and normalized content.');
        }
    }
}
