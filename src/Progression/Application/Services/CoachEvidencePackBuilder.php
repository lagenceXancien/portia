<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeImmutable;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;

final class CoachEvidencePackBuilder
{
    private const MAX_EVIDENCE = 12;
    private const MAX_EXCERPT_LENGTH = 800;
    private const MAX_TOTAL_LENGTH = 6500;

    private const ACTION_WORDS = [
        'action',
        'arbitrer',
        'bloque',
        'client',
        'decision',
        'echeance',
        'livrer',
        'objectif',
        'priorite',
        'projet',
        'repondre',
        'risque',
        'tache',
        'vendre',
    ];

    public function build(CoachContext $context, LearningGoalEntity $goal): CoachEvidencePack
    {
        $candidates = [];
        $seen = [];

        foreach ($context->sources() as $index => $source) {
            if (!$this->sourceBelongsToGoal($source, $goal)) {
                continue;
            }

            $excerpt = $this->excerpt($source->getSourceText());
            if ($excerpt === '') {
                continue;
            }

            $dedupeKey = $source->getSourceType()->value
                . ':' . (string) $source->getSourceId()
                . ':' . $this->fingerprint($excerpt);

            if (isset($seen[$dedupeKey])) {
                continue;
            }

            $seen[$dedupeKey] = true;
            $title = trim((string) ($source->getSourceTitle() ?? ''));
            $candidates[] = [
                'evidence_id' => $this->evidenceId($source, $index),
                'source_type' => $source->getSourceType()->value,
                'source_id' => $source->getSourceId(),
                'title' => $title,
                'excerpt' => $excerpt,
                'created_at' => $source->getCreatedAt()->format(DATE_ATOM),
                'score' => $this->score($source, $goal, $title, $excerpt),
            ];
        }

        usort(
            $candidates,
            static fn(array $a, array $b): int => [$b['score'], $b['created_at']] <=> [$a['score'], $a['created_at']]
        );

        $selected = [];
        $totalLength = 0;

        foreach ($candidates as $candidate) {
            if (count($selected) >= self::MAX_EVIDENCE) {
                break;
            }

            $length = mb_strlen($candidate['excerpt']);
            if ($totalLength + $length > self::MAX_TOTAL_LENGTH) {
                $remaining = self::MAX_TOTAL_LENGTH - $totalLength;
                if ($remaining < 180) {
                    break;
                }

                $candidate['excerpt'] = rtrim(mb_substr($candidate['excerpt'], 0, $remaining));
                $length = mb_strlen($candidate['excerpt']);
            }

            $selected[] = $candidate;
            $totalLength += $length;
        }

        return new CoachEvidencePack($selected, $this->typeCounts($selected));
    }

    private function evidenceId(ActivityLearningSourceEntity $source, int $index): string
    {
        $sourceId = $source->getSourceId() ?: (string) $source->getId();
        $hash = substr(hash('sha256', $source->getSourceType()->value . ':' . $sourceId . ':' . $source->getSourceText()), 0, 10);

        return sprintf('%s:%s:%02d', $source->getSourceType()->value, $hash, $index + 1);
    }

    private function sourceBelongsToGoal(ActivityLearningSourceEntity $source, LearningGoalEntity $goal): bool
    {
        return $source->getWorkspace()->getId()->equals($goal->getWorkspace()->getId())
            && $source->getUser()->getId()->equals($goal->getUser()->getId());
    }

    private function excerpt(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return '';
        }

        return mb_strlen($text) <= self::MAX_EXCERPT_LENGTH
            ? $text
            : rtrim(mb_substr($text, 0, self::MAX_EXCERPT_LENGTH));
    }

    private function score(ActivityLearningSourceEntity $source, LearningGoalEntity $goal, string $title, string $excerpt): int
    {
        $score = 20;
        $score += $this->recencyScore($source);
        $score += $this->domainScore($goal, $title . ' ' . $excerpt);
        $score += $title !== '' && mb_strlen($title) >= 4 ? 8 : 0;
        $score += $this->lengthScore($excerpt);
        $score += $this->actionabilityScore($excerpt);

        if (mb_strlen($excerpt) < 80) {
            $score -= 20;
        }

        if ($this->looksGeneric($excerpt)) {
            $score -= 12;
        }

        return max(0, min(100, $score));
    }

    private function lengthScore(string $text): int
    {
        $length = mb_strlen($text);

        return match (true) {
            $length >= 420 => 14,
            $length >= 220 => 10,
            $length >= 120 => 6,
            default => 0,
        };
    }

    private function recencyScore(ActivityLearningSourceEntity $source): int
    {
        $createdAt = DateTimeImmutable::createFromInterface($source->getCreatedAt());
        $days = max(0, (int) $createdAt->diff(new DateTimeImmutable())->format('%a'));

        return match (true) {
            $days <= 7 => 25,
            $days <= 30 => 18,
            $days <= 90 => 10,
            default => 4,
        };
    }

    private function domainScore(LearningGoalEntity $goal, string $text): int
    {
        $goalText = implode(' ', array_filter([
            $goal->getTitle(),
            $goal->getGoalType()->value,
            $goal->getCoachType()->value,
            $goal->getJobTitle(),
            $goal->getResponsibilities(),
            $goal->getDesiredOutcome(),
        ]));
        $goalTokens = $this->tokens($goalText);
        $textTokens = array_fill_keys($this->tokens($text), true);
        $overlap = 0;

        foreach ($goalTokens as $token) {
            if (isset($textTokens[$token])) {
                $overlap++;
            }
        }

        return min(20, $overlap * 6);
    }

    private function actionabilityScore(string $text): int
    {
        $normalized = $this->normalize($text);
        $hits = 0;

        foreach (self::ACTION_WORDS as $word) {
            if (str_contains($normalized, $word)) {
                $hits++;
            }
        }

        return min(14, $hits * 4);
    }

    private function looksGeneric(string $text): bool
    {
        $normalized = $this->normalize($text);

        return strlen($normalized) < 40
            || str_contains($normalized, 'lorem ipsum')
            || str_contains($normalized, 'sans titre')
            || str_contains($normalized, 'untitled')
            || str_contains($normalized, 'test test');
    }

    /**
     * @param list<array{source_type:string}> $evidence
     * @return array<string,int>
     */
    private function typeCounts(array $evidence): array
    {
        $counts = [];

        foreach ($evidence as $item) {
            $type = $item['source_type'];
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        ksort($counts);
        return $counts;
    }

    private function fingerprint(string $text): string
    {
        return substr(hash('sha256', $this->normalize($text)), 0, 16);
    }

    /**
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]{4,}/u', $this->normalize($text), $matches);

        return array_values(array_unique($matches[0] ?? []));
    }

    private function normalize(string $text): string
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));

        return strtr($normalized, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
        ]);
    }
}
