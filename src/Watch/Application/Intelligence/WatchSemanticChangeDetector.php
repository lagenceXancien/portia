<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Watch\Domain\Intelligence\NormalizedWatchContent;

final class WatchSemanticChangeDetector
{
    public function novelty(NormalizedWatchContent $current, ?NormalizedWatchContent $previous): float
    {
        if ($previous === null) {
            return 1.0;
        }
        if (hash_equals($current->contentHash, $previous->contentHash)) {
            return 0.0;
        }

        return round(1.0 - $this->similarity($current->text, $previous->text), 4);
    }

    public function similarity(string $left, string $right): float
    {
        $leftTokens = $this->tokens($left);
        $rightTokens = $this->tokens($right);
        if ($leftTokens === [] && $rightTokens === []) {
            return 1.0;
        }
        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }
        $intersection = count(array_intersect_key($leftTokens, $rightTokens));
        $union = count($leftTokens + $rightTokens);
        return $intersection / $union;
    }

    /** @return array<string,true> */
    private function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part) >= 3) {
                $tokens[$part] = true;
            }
        }
        return $tokens;
    }
}
