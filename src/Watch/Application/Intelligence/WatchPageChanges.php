<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

/**
 * « Report every change of the page » (trou n°14): the passages that differ between two readings,
 * once dates, times and counters are set aside, so a page that only shows today's date or a
 * visit count stays quiet while a price or a sentence that changed is reported.
 */
final class WatchPageChanges
{
    /** At most this many passages are reported per reading: a page rewritten from top to bottom says so in a few. */
    public const MAX_PASSAGES = 5;
    private const MONTHS = 'janvier|février|fevrier|mars|avril|mai|juin|juillet|août|aout|septembre|octobre|novembre'
        . '|décembre|decembre|january|february|march|april|may|june|july|august|september|october|november|december'
        . '|janv|févr|fevr|avr|juil|sept|oct|nov|déc|dec|jan|feb|mar|apr|jun|jul|aug|sep';
    private const DAYS = 'lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche'
        . '|monday|tuesday|wednesday|thursday|friday|saturday|sunday';
    private const COUNTED = 'vues?|views?|visites?|visits?|visiteurs?|visitors?|abonnés?|followers?|likes?'
        . "|j'aime|commentaires?|comments?|partages?|shares?|lectures?|reads?";

    /** @return list<array{before: string, after: string}> */
    public function between(string $previous, string $current): array
    {
        $before = self::passages($previous);
        $after = self::passages($current);
        $removed = array_values(array_diff_key($before, $after));
        $added = array_values(array_diff_key($after, $before));
        $pairs = [];
        $count = min(self::MAX_PASSAGES, max(count($removed), count($added)));
        for ($index = 0; $index < $count; ++$index) {
            $pairs[] = ['before' => $removed[$index] ?? '', 'after' => $added[$index] ?? ''];
        }

        return $pairs;
    }

    /** @return array<string, string> each passage, keyed by its text without dates, times or counters */
    private static function passages(string $text): array
    {
        $passages = [];
        foreach (preg_split('/\n+/u', $text) ?: [] as $line) {
            foreach (preg_split('/(?<=[.!?…])\s+(?=\p{Lu})/u', trim($line)) ?: [] as $sentence) {
                $sentence = trim($sentence);
                $key = self::masked($sentence);
                if (preg_match('/[\p{L}\p{N}]/u', $key) === 1) {
                    $passages[$key] ??= $sentence;
                }
            }
        }

        return $passages;
    }

    /** The passage with what changes at every visit replaced by « # ». */
    public static function masked(string $passage): string
    {
        $rules = [
            // 2026-10-25, 2026-10-25T08:44:25Z
            '/\b\d{4}-\d{2}-\d{2}(?:[T ][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?\b/u',
            // 25/10/2026, 25.10.26, 10-25-2026
            '/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b/u',
            // lundi 25 octobre 2026, 25 oct. 2026, October 25, 2026
            '/\b(?:(?:' . self::DAYS . '),?\s+)?\d{1,2}(?:er|st|nd|rd|th)?\s+(?:' . self::MONTHS
                . ')\.?(?:\s+\d{4})?/iu',
            '/\b(?:' . self::MONTHS . ')\.?\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?/iu',
            // 08:44, 8h44, 08:44:25
            '/\b\d{1,2}[:h]\d{2}(?::\d{2})?\b/u',
            // il y a 3 minutes, 3 hours ago
            '/\bil y a\s+\d+\s+\p{L}+/iu',
            '/\b\d+\s+\p{L}+\s+ago\b/iu',
            // 1 245 vues, 12k views
            '/\b\d[\d\s.,]*[kKmM]?\s*(?:' . self::COUNTED . ')\b/u',
        ];
        $masked = $passage;
        foreach ($rules as $rule) {
            $masked = preg_replace($rule, '#', $masked) ?? $masked;
        }

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $masked) ?? $masked));
    }
}
