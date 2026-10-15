<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorInlineMarkupConverter
{
    public function markdownToHtml(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // The editor's own tags (Tiptap): an AI's or a Routine's bold is stored as the person's is.
        $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/\*(.+?)\*/u', '<em>$1</em>', $text) ?? $text;
        $text = preg_replace('/`(.+?)`/u', '<code>$1</code>', $text) ?? $text;

        return preg_replace(
            '/\[([^\]]+)\]\(([^)]+)\)/u',
            '<a href="$2">$1</a>',
            $text
        ) ?? $text;
    }

    public function htmlToMarkdown(string $html): string
    {
        $text = $html;
        $text = preg_replace(
            '/<\s*(strong|b)\s*>(.*?)<\s*\/\s*\1\s*>/isu',
            '**$2**',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/<\s*(em|i)\s*>(.*?)<\s*\/\s*\1\s*>/isu',
            '*$2*',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/<\s*(s|strike|del)\s*>(.*?)<\s*\/\s*\1\s*>/isu',
            '~~$2~~',
            $text
        ) ?? $text;
        $text = preg_replace('/<\s*u\s*>(.*?)<\s*\/\s*u\s*>/isu', '<u>$1</u>', $text) ?? $text;
        $text = preg_replace('/<\s*code\s*>(.*?)<\s*\/\s*code\s*>/isu', '`$1`', $text) ?? $text;
        $text = preg_replace(
            '/<\s*mark\b[^>]*>(.*?)<\s*\/\s*mark\s*>/isu',
            '==$1==',
            $text
        ) ?? $text;
        $text = preg_replace(
            '/<\s*a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\s*\/\s*a\s*>/isu',
            '[$2]($1)',
            $text
        ) ?? $text;
        $text = preg_replace('/<br\s*\/?>/iu', "\n", $text) ?? $text;

        return html_entity_decode(
            strip_tags($text),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }
}
