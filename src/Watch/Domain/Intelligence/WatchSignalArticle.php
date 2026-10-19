<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

/**
 * One verified signal, read as a short article rather than a bare sentence:
 * what happened, what it means, what to remember, and what it changes for the
 * person who set the watch up.
 */
final readonly class WatchSignalArticle
{
    /** @param list<string> $takeaways */
    public function __construct(
        public string $headline,
        public string $summary,
        public string $analysis,
        public array $takeaways,
        public string $soWhat,
        public float $credits = 0.0,
        public string $promptVersion = '',
        public string $schemaVersion = '',
    ) {
    }

    /**
     * @return array{
     *     headline:string,summary:string,analysis:string,takeaways:list<string>,so_what:string
     * }
     */
    public function toArray(): array
    {
        return [
            'headline' => $this->headline,
            'summary' => $this->summary,
            'analysis' => $this->analysis,
            'takeaways' => $this->takeaways,
            'so_what' => $this->soWhat,
        ];
    }
}
