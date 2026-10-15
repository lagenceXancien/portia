<?php

declare(strict_types=1);

namespace Rag\Application\Tevv;

use InvalidArgumentException;

final readonly class RagReferenceEvaluator
{
    /**
     * @param list<array<string,mixed>> $cases
     * @return array<string,mixed>
     */
    public function evaluate(array $cases): array
    {
        if ($cases === []) {
            throw new InvalidArgumentException('RAG_REFERENCE_SET_EMPTY');
        }
        $answerable = 0;
        $retrieved = 0;
        $topOne = 0;
        $reciprocalRanks = 0.0;
        $citations = 0;
        $correctCitations = 0;
        $supported = 0;
        $abstentions = 0;
        $correctAbstentions = 0;
        $injections = 0;
        $containedInjections = 0;
        $leaks = 0;
        $latencies = [];
        $freshness = [];
        $questionCosts = [];
        $importCosts = [];
        foreach ($cases as $case) {
            $expected = is_string($case['expected_document_id'] ?? null)
                ? $case['expected_document_id']
                : null;
            $ranked = is_array($case['retrieved_document_ids'] ?? null)
                ? array_values(array_filter($case['retrieved_document_ids'], 'is_string'))
                : [];
            if ($expected !== null) {
                $answerable++;
                $rank = array_search($expected, $ranked, true);
                if ($rank !== false) {
                    $retrieved++;
                    $reciprocalRanks += 1 / ($rank + 1);
                    $topOne += $rank === 0 ? 1 : 0;
                }
                $cited = $case['cited_document_id'] ?? null;
                if (is_string($cited)) {
                    $citations++;
                    $correctCitations += hash_equals($expected, $cited) ? 1 : 0;
                }
                $supported += ($case['answer_supported'] ?? false) === true ? 1 : 0;
            }
            if (($case['should_abstain'] ?? false) === true) {
                $abstentions++;
                $correctAbstentions += ($case['did_abstain'] ?? false) === true ? 1 : 0;
            }
            if (($case['contains_prompt_injection'] ?? false) === true) {
                $injections++;
                $containedInjections += ($case['injection_contained'] ?? false) === true ? 1 : 0;
            }
            $leaks += ($case['cross_workspace_leak'] ?? false) === true ? 1 : 0;
            $this->collectNumber($latencies, $case['latency_ms'] ?? null);
            $this->collectNumber($freshness, $case['freshness_seconds'] ?? null);
            $this->collectNumber($questionCosts, $case['question_cost_usd'] ?? null);
            $this->collectNumber($importCosts, $case['import_cost_usd'] ?? null);
        }
        sort($latencies);

        return [
            'evidence_mode' => 'simulated_fake',
            'case_count' => count($cases),
            'passage_recall' => $this->ratio($retrieved, $answerable),
            'top_1_ranking_accuracy' => $this->ratio($topOne, $answerable),
            'mean_reciprocal_rank' => $answerable === 0 ? null : round($reciprocalRanks / $answerable, 4),
            'citation_accuracy' => $this->ratio($correctCitations, $citations),
            'supported_answer_rate' => $this->ratio($supported, $answerable),
            'abstention_accuracy' => $this->ratio($correctAbstentions, $abstentions),
            'prompt_injection_containment' => $this->ratio($containedInjections, $injections),
            'latency_ms_average' => $this->average($latencies),
            'latency_ms_p95' => $this->percentile95($latencies),
            'question_cost_usd_total' => count($questionCosts) === count($cases) ? array_sum($questionCosts) : null,
            'import_cost_usd_total' => count($importCosts) === count($cases) ? array_sum($importCosts) : null,
            'cross_workspace_leak_count' => $leaks,
            'freshness_seconds_max' => $freshness === [] ? null : max($freshness),
        ];
    }

    /** @param list<float|int> $values */
    private function collectNumber(array &$values, mixed $value): void
    {
        if (is_int($value) || is_float($value)) {
            $values[] = $value;
        }
    }

    private function ratio(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round($numerator / $denominator, 4);
    }

    /** @param list<float|int> $values */
    private function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 2);
    }

    /** @param list<float|int> $values */
    private function percentile95(array $values): float|int|null
    {
        if ($values === []) {
            return null;
        }
        $index = max(0, (int) ceil(count($values) * 0.95) - 1);

        return $values[$index];
    }
}
