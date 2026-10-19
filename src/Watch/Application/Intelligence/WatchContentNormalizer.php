<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Watch\Domain\Intelligence\NormalizedWatchContent;

final class WatchContentNormalizer
{
    private const MAX_TEXT_BYTES = 2_000_000;
    private const EXCERPT_MAX = 400;
    private const EXCERPT_ENOUGH = 180;
    private const EXCERPT_MIN_WORDS = 12;

    public function normalize(string $content, string $contentType = 'text/html'): NormalizedWatchContent
    {
        $content = str_contains(mb_strtolower($contentType), 'html')
            ? self::normalizeHtml($content)
            : self::normalizeMarkdown($content);

        $content = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $content);
        $content = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $content) ?? $content;
        $content = preg_replace('/[ \t]+/u', ' ', $content) ?? $content;
        $content = preg_replace('/\s*\n\s*/u', "\n", $content) ?? $content;
        $content = trim(preg_replace('/\n{3,}/u', "\n\n", $content) ?? $content);
        if (strlen($content) > self::MAX_TEXT_BYTES) {
            $content = mb_strcut($content, 0, self::MAX_TEXT_BYTES, 'UTF-8');
        }

        $tokens = preg_split('/\s+/u', $content, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return new NormalizedWatchContent(
            $content,
            hash('sha256', $content),
            self::excerpt($content),
            count($tokens),
        );
    }

    private static function normalizeHtml(string $content): string
    {
        $content = preg_replace(
            '#<(script|style|noscript|svg|template)[^>]*>.*?</\1>#isu',
            ' ',
            $content,
        ) ?? $content;
        $content = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr)>#iu', "\n", $content) ?? $content;

        return html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function normalizeMarkdown(string $content): string
    {
        $content = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]\s|\d+[.)]\s)/mu', ' ', $content) ?? $content;
        $content = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $content) ?? $content;

        return preg_replace('/[`*_~]{1,3}/u', '', $content) ?? $content;
    }

    /**
     * The first prose of the page, not its first characters.
     *
     * A stripped page opens with its menu, its breadcrumb and its category
     * tags, so taking the opening 500 characters yields "Intelligence
     * artificielle / Numérique / Intelligence artificielle en France" — the
     * navigation, read aloud. A reader deciding whether to open a source needs
     * the lead instead.
     */
    private static function excerpt(string $content): string
    {
        $excerpt = '';
        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if (!self::readsAsProse($line)) {
                continue;
            }
            $excerpt = $excerpt === '' ? $line : $excerpt . ' ' . $line;
            if (mb_strlen($excerpt) >= self::EXCERPT_ENOUGH) {
                break;
            }
        }

        // A video page or a link farm has no lead. Its opening — skip links,
        // player controls, menu entries — is noise, and a citation card
        // carrying its outlet and its title reads better without any of it.
        return $excerpt === '' ? '' : self::clip($excerpt, self::EXCERPT_MAX);
    }

    /**
     * Navigation entries are short and unpunctuated; a sentence is neither.
     * Consent and paywall banners pass that test, so the few that recur across
     * the web are named outright.
     */
    private static function readsAsProse(string $line): bool
    {
        if (preg_match('/[.!?…]/u', $line) !== 1) {
            return false;
        }
        if (count(preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: []) < self::EXCERPT_MIN_WORDS) {
            return false;
        }

        return preg_match(
            '/\b(cookies?|consentement|politique de confidentialit|javascript|'
            . 'abonn(e|ez|ement)|newsletter|inscrivez-vous|accept(er|ez) (les|notre))\b/iu',
            $line,
        ) !== 1;
    }

    /** Cuts on a word boundary: a lead sliced mid-word reads as a bug. */
    private static function clip(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $cut = mb_substr($text, 0, $limit);
        $lastSpace = mb_strrpos($cut, ' ');

        return rtrim($lastSpace === false ? $cut : mb_substr($cut, 0, $lastSpace), " ,;:") . '…';
    }
}
