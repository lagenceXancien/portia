<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;

final class CoachContext
{
    /**
     * @param list<ActivityLearningSourceEntity> $sources
     * @param list<string> $allowedSourceTypes
     * @param array<string,int> $sourceTypeCounts
     */
    public function __construct(
        private array $sources,
        private array $allowedSourceTypes,
        private array $sourceTypeCounts,
        private ?DateTimeInterface $periodStart = null,
        private ?DateTimeInterface $periodEnd = null
    ) {
    }

    /**
     * @return list<ActivityLearningSourceEntity>
     */
    public function sources(): array
    {
        return $this->sources;
    }

    public function sourceCount(): int
    {
        return count($this->sources);
    }

    /**
     * @return array<string,int>
     */
    public function sourceTypeCounts(): array
    {
        return $this->sourceTypeCounts;
    }

    public function status(): string
    {
        return match (true) {
            $this->sourceCount() === 0 => 'empty',
            $this->sourceCount() < 5 => 'weak',
            $this->sourceCount() < 12 => 'usable',
            default => 'strong',
        };
    }

    /**
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        return [
            'eligible_source_count' => $this->sourceCount(),
            'source_type_counts' => $this->sourceTypeCounts,
            'allowed_source_types' => $this->allowedSourceTypes,
            'status' => $this->status(),
            'source_period_start' => $this->periodStart?->format(DATE_ATOM),
            'source_period_end' => $this->periodEnd?->format(DATE_ATOM),
        ];
    }
}
