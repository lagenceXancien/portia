<?php

declare(strict_types=1);

namespace Progression\Application\Services;

final class CoachEvidencePack
{
    /**
     * @param list<array{
     *     evidence_id:string,
     *     source_type:string,
     *     source_id:?string,
     *     title:string,
     *     excerpt:string,
     *     created_at:?string,
     *     score:int
     * }> $evidence
     * @param array<string,int> $typeCounts
     */
    public function __construct(
        private array $evidence,
        private array $typeCounts
    ) {
    }

    public function count(): int
    {
        return count($this->evidence);
    }

    /**
     * @return list<array{
     *     evidence_id:string,
     *     source_type:string,
     *     source_id:?string,
     *     title:string,
     *     excerpt:string,
     *     created_at:?string,
     *     score:int
     * }>
     */
    public function evidence(): array
    {
        return $this->evidence;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_values(array_map(
            static fn(array $evidence): string => $evidence['evidence_id'],
            $this->evidence
        ));
    }

    /**
     * @return array<string,int>
     */
    public function typeCounts(): array
    {
        return $this->typeCounts;
    }

    public function status(): string
    {
        return match (true) {
            $this->count() === 0 => 'empty',
            $this->count() < 5 => 'weak',
            $this->count() < 10 => 'usable',
            default => 'strong',
        };
    }

    /**
     * @return list<string>
     */
    public function snippets(): array
    {
        return array_values(array_map(
            static fn(array $evidence): string => sprintf(
                '[%s] [%s: %s] %s',
                $evidence['evidence_id'],
                $evidence['source_type'],
                $evidence['title'] !== '' ? $evidence['title'] : 'Sans titre',
                $evidence['excerpt']
            ),
            $this->evidence
        ));
    }

    /**
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        return [
            'evidence_count' => $this->count(),
            'evidence_type_counts' => $this->typeCounts,
            'evidence_status' => $this->status(),
        ];
    }
}
