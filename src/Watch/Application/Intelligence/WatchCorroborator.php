<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\Intelligence\EvidenceBackedClaim;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;

final class WatchCorroborator
{
    private const SEVERITY_RANK = [
        'info' => 0,
        'low' => 1,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    /**
     * Two outlets rarely word the same event identically, so hashing the claim
     * text alone lets one piece of news through twice. These two constants say
     * when two wordings are the same event.
     *
     * The overlap coefficient — shared words over the shorter claim — is used
     * rather than Jaccard so a terse claim and a detailed one can still match.
     * The floor on shared words is what stops a merge resting on nothing but
     * domain boilerplate: "European Union", "officially" and the like recur in
     * every claim of a regulatory watch and prove nothing on their own.
     */
    private const RESTATEMENT_OVERLAP = 0.5;
    private const RESTATEMENT_MIN_SHARED = 3;

    /** Words carried by nearly every French claim; they cannot identify an event. */
    private const NOISE_WORDS = [
        'avec', 'cette', 'comme', 'dans', 'depuis', 'elle', 'entre', 'leur', 'leurs',
        'mais', 'meme', 'pour', 'plus', 'pres', 'sans', 'sous', 'sur', 'tous', 'tout',
        'toute', 'toutes', 'vers', 'etre', 'avoir', 'fait', 'faire', 'selon', 'ainsi',
        'donc', 'aussi', 'encore', 'deja', 'apres', 'avant', 'lors', 'nouveau',
        'nouvelle', 'nouvelles', 'nouveaux',
    ];

    public function __construct(private WatchAlertPolicy $policy)
    {
    }

    /**
     * @param list<EvidenceBackedClaim> $claims
     * @return list<CorroboratedWatchSignal>
     */
    public function corroborate(array $claims, float $minConfidence = 0.85, float $minNovelty = 0.70): array
    {
        $groups = [];
        foreach ($claims as $claim) {
            $groups[$claim->candidate->semanticKey][] = $claim;
        }
        $groups = $this->mergeRestatements($groups);

        $signals = [];
        foreach ($groups as $semanticKey => $group) {
            $signals[] = $this->corroborateGroup(
                (string) $semanticKey,
                $group,
                $minConfidence,
                $minNovelty,
            );
        }

        return $signals;
    }

    /**
     * Each page change on its own (trou n°14, 27/10): two price lines share words but are
     * two changes, so no restatement is folded. Only the very same change is one signal.
     *
     * @param list<EvidenceBackedClaim> $claims
     * @return list<CorroboratedWatchSignal>
     */
    public function corroborateEach(array $claims): array
    {
        $groups = [];
        foreach ($claims as $claim) {
            $groups[$claim->candidate->semanticKey][] = $claim;
        }
        $signals = [];
        foreach ($groups as $semanticKey => $group) {
            $signals[] = $this->corroborateGroup((string) $semanticKey, $group, 0.85, 0.70);
        }

        return $signals;
    }

    /**
     * @param non-empty-list<EvidenceBackedClaim> $group
     */
    private function corroborateGroup(
        string $semanticKey,
        array $group,
        float $minConfidence,
        float $minNovelty,
    ): CorroboratedWatchSignal {
        $domains = $references = $urls = [];
        $eventDate = $publishedAt = null;
        $confidence = $novelty = $weight = 0.0;
        $official = false;
        $severity = WatchSignalSeverity::INFO;

        foreach ($group as $item) {
            $domains[$item->domain] = true;
            $references[$item->evidenceRef] = true;
            $urls[$item->sourceUrl] = true;
            $eventDate ??= $item->candidate->eventDate;
            if ($item->publishedAt !== null && ($publishedAt === null || $item->publishedAt > $publishedAt)) {
                $publishedAt = $item->publishedAt;
            }
            $sourceWeight = 0.5 + (max(0.0, min(1.0, $item->sourceReliability)) / 2.0);
            $confidence += $item->candidate->confidence * $sourceWeight;
            $novelty = max($novelty, $item->candidate->novelty);
            $weight += $sourceWeight;
            $official = $official || $item->sourcePrimary;
            if (self::SEVERITY_RANK[$item->candidate->severity->value] > self::SEVERITY_RANK[$severity->value]) {
                $severity = $item->candidate->severity;
            }
        }

        $confidence = $weight > 0.0 ? min(1.0, $confidence / $weight) : 0.0;
        $sourceCount = count($domains);
        $first = $group[0]->candidate;

        return new CorroboratedWatchSignal(
            $first->claim,
            new WatchSignalAssessment(
                $severity,
                round($confidence, 4),
                round($novelty, 4),
                $sourceCount,
                $official ? WatchSourceAuthority::PRIMARY : WatchSourceAuthority::STANDARD,
            ),
            new WatchSignalEvidence(
                $semanticKey,
                array_keys($references),
                self::nonEmptyKeys($domains),
                $publishedAt,
                $first->type,
                $eventDate,
                self::nonEmptyKeys($urls),
                $first->sourceQuote,
            ),
            $this->policy->decide(
                $severity,
                $confidence,
                $novelty,
                $sourceCount,
                $official,
                $minConfidence,
                $minNovelty,
            ),
        );
    }

    /**
     * @param array<string,bool> $values
     * @return list<string>
     */
    private static function nonEmptyKeys(array $values): array
    {
        return array_values(array_filter(
            array_keys($values),
            static fn(string $value): bool => $value !== '',
        ));
    }

    /**
     * Folds groups that restate the same event into one. Two outlets covering
     * one decision is corroboration, not two pieces of news: merging them is
     * what makes "confirmed by N sources" true and stops the reader receiving
     * the same story twice.
     *
     * The surviving key is the smallest of the cluster, so a replay of the same
     * run lands on the same key and persists nothing twice.
     *
     * @param array<string,non-empty-list<EvidenceBackedClaim>> $groups
     * @return array<string,non-empty-list<EvidenceBackedClaim>>
     */
    private function mergeRestatements(array $groups): array
    {
        $tokens = [];
        foreach ($groups as $key => $group) {
            $tokens[$key] = self::significantWords($group[0]->candidate->claim);
        }

        $merged = [];
        foreach ($groups as $key => $group) {
            $target = null;
            foreach (array_keys($merged) as $candidateKey) {
                if (self::restates($tokens[$key], $tokens[$candidateKey])) {
                    $target = $candidateKey;
                    break;
                }
            }
            if ($target === null) {
                $merged[$key] = $group;
                continue;
            }
            $merged[$target] = [...$merged[$target], ...$group];
            // Keeping the smallest key makes the outcome independent of the
            // order sources happened to be collected in.
            if (strcmp((string) $key, (string) $target) < 0) {
                $merged[$key] = $merged[$target];
                $tokens[$key] = $tokens[$target];
                unset($merged[$target]);
            }
        }

        return $merged;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function restates(array $left, array $right): bool
    {
        $shortest = min(count($left), count($right));
        if ($shortest === 0) {
            return false;
        }
        $shared = count(array_intersect($left, $right));

        return $shared >= self::RESTATEMENT_MIN_SHARED
            && ($shared / $shortest) >= self::RESTATEMENT_OVERLAP;
    }

    /** @return list<string> */
    private static function significantWords(string $claim): array
    {
        $claim = mb_strtolower(trim($claim));
        $claim = strtr(
            $claim,
            [
                'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e',
                'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o',
                'ù' => 'u', 'û' => 'u', 'ü' => 'u', '’' => ' ', "'" => ' ',
            ],
        );
        $words = preg_split('/[^a-z0-9]+/u', $claim, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            static fn(string $word): bool => mb_strlen($word) >= 4
                && !in_array($word, self::NOISE_WORDS, true),
        )));
    }
}
