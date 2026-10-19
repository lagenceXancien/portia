<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;

final class MemoryRankingService
{
    private const MAX_PINNED = 5;
    private const MIN_QUERY_LENGTH = 4;
    private const MIN_QUERY_TERMS = 2;
    private const WEIGHT_SEMANTIC = 0.48;
    private const WEIGHT_LEXICAL = 0.28;
    private const BOOST_PINNED = 0.20;
    private const BOOST_RECENCY = 0.04;

    public function __construct(
        private MemoryText $text,
    ) {
    }

    public function deservesEmbedding(string $query): bool
    {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return false;
        }

        return count($this->text->tokens($query))
            >= self::MIN_QUERY_TERMS;
    }

    /**
     * @param list<MemoryEntity> $memories
     * @param array<string,float> $semanticScores
     * @return list<MemoryEntity>
     */
    public function select(
        array $memories,
        string $query,
        array $semanticScores,
        int $topN,
    ): array {
        $ranked = $this->rank(
            $memories,
            $query,
            $semanticScores,
        );

        return $this->withPinned(
            array_slice($ranked, 0, max(1, $topN)),
            $memories,
        );
    }

    /**
     * @param list<MemoryEntity> $memories
     * @param array<string,float> $semanticScores
     * @return list<MemoryEntity>
     */
    private function rank(
        array $memories,
        string $query,
        array $semanticScores,
    ): array {
        $terms = array_keys($this->text->tokens($query));
        $total = count($memories);
        $scored = [];

        foreach ($memories as $position => $memory) {
            $memoryId = (string) $memory->getId()->getValue();
            $content = (string) $memory->getContent()->value;
            $score = self::WEIGHT_SEMANTIC
                * ($semanticScores[$memoryId] ?? 0.0);
            $score += self::WEIGHT_LEXICAL
                * $this->lexicalScore($content, $terms);
            $score += $memory->isPinned() ? self::BOOST_PINNED : 0.0;
            $score += self::BOOST_RECENCY
                * (1.0 - ($position / max(1, $total)));

            $scored[] = [
                'memory' => $memory,
                'score' => $score,
                'position' => $position,
            ];
        }

        usort(
            $scored,
            static fn(array $left, array $right): int =>
                $right['score'] <=> $left['score']
                ?: $left['position'] <=> $right['position'],
        );

        return array_map(
            static fn(array $entry): MemoryEntity => $entry['memory'],
            $scored,
        );
    }

    /**
     * @param list<string> $terms
     */
    private function lexicalScore(
        string $content,
        array $terms,
    ): float {
        if ($terms === []) {
            return 0.0;
        }

        $haystack = $this->text->normalize($content);
        $hits = 0;
        foreach ($terms as $term) {
            if (str_contains($haystack, $this->text->normalize($term))) {
                $hits++;
            }
        }

        return min(1.0, $hits / max(1, count($terms)));
    }

    /**
     * @param list<MemoryEntity> $selected
     * @param list<MemoryEntity> $all
     * @return list<MemoryEntity>
     */
    private function withPinned(array $selected, array $all): array
    {
        $seen = [];
        foreach ($selected as $memory) {
            $seen[(string) $memory->getId()->getValue()] = true;
        }

        $added = 0;
        foreach ($all as $memory) {
            if ($added >= self::MAX_PINNED) {
                break;
            }

            $memoryId = (string) $memory->getId()->getValue();
            if (!$memory->isPinned() || isset($seen[$memoryId])) {
                continue;
            }

            array_unshift($selected, $memory);
            $seen[$memoryId] = true;
            $added++;
        }

        return $selected;
    }
}
