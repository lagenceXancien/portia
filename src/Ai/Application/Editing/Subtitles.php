<?php

declare(strict_types=1);

namespace Ai\Application\Editing;

/**
 * Subtitles from timed words (t16 lot 3, 29/09). « lines »: short phrases, 7 words
 * or 42 characters at most, cut at a pause or at the end of a sentence, each on
 * screen at least 1 s. « words »: one word at a time, the social-network style.
 */
final class Subtitles
{
    /** « karaoke »: the phrases of « lines », each word taking the highlight colour as it is said. */
    public const MODES = ['lines', 'words', 'karaoke'];
    private const MAX_WORDS = 7;
    private const MAX_CHARS = 42;
    private const PAUSE = 0.6;

    /**
     * Timed words back to the transcript's own spelling (29/09): whisper times words without
     * their punctuation and splits elisions (« d » + « été »); the full text has both. Each
     * token of the text takes the words it covers, with the first one's start and the last one's end.
     *
     * @param list<array{text: string, start: float, end: float}> $words
     * @return list<array{text: string, start: float, end: float}>
     */
    public static function align(array $words, string $text): array
    {
        $plain = fn (string $s) => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
        $tokens = array_values(array_filter(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn ($t) => $plain($t) !== ''));
        $count = count($words);
        // The words from $from that spell $target once joined: the index after them, or null.
        $join = function (int $from, string $target) use ($words, $count, $plain): ?int {
            $joined = '';
            $i = $from;
            while ($i < $count && mb_strlen($joined) < mb_strlen($target)) { $joined .= $plain($words[$i]['text']); $i++; }
            return $joined === $target && $i > $from ? $i : null;
        };
        $out = [];
        $i = 0;
        $missed = 0;
        foreach ($tokens as $token) {
            $target = $plain($token);
            // The same word, or a few extra heard words skipped (29/09: a brand name the model misheard).
            foreach ([0, 1, 2, 3] as $skip) {
                $next = $i + $skip < $count ? $join($i + $skip, $target) : null;
                if ($next !== null) { $out[] = ['text' => $token, 'start' => $words[$i + $skip]['start'], 'end' => $words[$next - 1]['end']]; $i = $next; continue 2; }
            }
            // A word heard differently takes the time of the word heard in its place.
            $missed++;
            if ($i < $count) { $out[] = ['text' => $token, 'start' => $words[$i]['start'], 'end' => $words[$i]['end']]; $i++; continue; }
            $after = $out === [] ? 0.0 : end($out)['end'];
            $out[] = ['text' => $token, 'start' => $after, 'end' => $after + 0.3];
        }
        // ponytail: a text that mostly disagrees keeps the words as heard.
        return $tokens === [] || $missed > count($tokens) * 0.4 ? $words : $out;
    }

    /**
     * @param list<array{text: string, start: float, end: float}> $words in film time, in order
     * @return list<array{text: string, start: float, end: float}>
     */
    public static function cues(array $words, string $mode = 'lines'): array
    {
        $words = array_values(array_filter($words, fn ($w) => trim($w['text']) !== '' && $w['end'] > $w['start']));
        if ($words === []) { return []; }
        $round = fn (float $v) => round($v, 2);

        if ($mode === 'words') {
            $cues = [];
            foreach ($words as $i => $word) {
                $next = $words[$i + 1]['start'] ?? $word['end'] + 0.3;
                $cues[] = ['text' => trim($word['text']), 'start' => $round($word['start']), 'end' => $round(max($word['start'] + 0.25, min($next, $word['end'] + 0.3)))];
            }
            return self::apart($cues);
        }

        $cues = [];
        $current = [];
        $karaoke = $mode === 'karaoke';
        $flush = function () use (&$current, &$cues, $round, $karaoke): void {
            if ($current === []) { return; }
            $cues[] = ['text' => implode(' ', array_map(fn ($w) => trim($w['text']), $current)),
                'start' => $round($current[0]['start']), 'end' => $round(max(end($current)['end'], $current[0]['start'] + 1.0))]
                + ($karaoke ? ['words' => array_map(fn ($w) => ['text' => trim($w['text']), 'start' => $round($w['start']), 'end' => $round($w['end'])], $current)] : []);
            $current = [];
        };
        foreach ($words as $i => $word) {
            $length = mb_strlen(implode(' ', array_map(fn ($w) => trim($w['text']), [...$current, $word])));
            if ($current !== [] && (count($current) >= self::MAX_WORDS || $length > self::MAX_CHARS || $word['start'] - end($current)['end'] > self::PAUSE)) { $flush(); }
            $current[] = $word;
            if (preg_match('/[.!?…]$/u', trim($word['text']))) { $flush(); }
        }
        $flush();
        return self::apart($cues);
    }

    /** A cue never runs into the next one. */
    private static function apart(array $cues): array
    {
        foreach ($cues as $i => $cue) {
            if (isset($cues[$i + 1]) && $cue['end'] > $cues[$i + 1]['start']) { $cues[$i]['end'] = $cues[$i + 1]['start']; }
        }
        return $cues;
    }
}
