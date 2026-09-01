<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class ReasoningSummaryFormatter
{
    public static function summarize(string $reasoning, int $limit = 100): string
    {
        $reasoning = trim($reasoning);

        if ($reasoning === '') {
            return '';
        }

        if (preg_match('/^\s*(?:\*\*|__)(.+?)(?:\*\*|__)(?=\s|$)/su', $reasoning, $match)) {
            return self::truncate(self::toPlainText($match[1]), $limit);
        }

        $text = self::toPlainText($reasoning);

        if (preg_match('/^(.+?[.!?])(?:\s|$)/su', $text, $match)) {
            $sentence = $match[1];
            if (mb_strlen($sentence) <= $limit) {
                return $sentence;
            }
        }

        return self::truncate($text, $limit);
    }

    private static function toPlainText(string $markdown): string
    {
        $text = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $markdown) ?? $markdown;
        $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;
        $text = preg_replace('/^\s{0,3}(?:#{1,6}|>|[-+*]\s|\d+[.)]\s)\s*/mu', '', $text) ?? $text;
        $text = str_replace(['```', '**', '__', '~~', '`'], '', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function truncate(string $text, int $limit): string
    {
        if ($text === '' || mb_strlen($text) <= $limit) {
            return $text;
        }

        $suffix = '...';
        $truncated = mb_substr($text, 0, max(1, $limit - strlen($suffix)));
        $lastSpace = mb_strrpos($truncated, ' ');
        if ($lastSpace !== false && $lastSpace > (int) ($limit * 0.8)) {
            $truncated = mb_substr($truncated, 0, $lastSpace);
        }

        return rtrim($truncated) . $suffix;
    }
}
