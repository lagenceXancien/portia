<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorDocumentFormatter
{
    public function blankEditorValue(): array
    {
        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => [],
            'version' => '2.0.0',
        ];
    }

    public function markdownToEditorValue(?string $markdown): array
    {
        $markdown = trim((string) $markdown);
        if ($markdown === '') {
            return $this->blankEditorValue();
        }

        $blocks = [];
        $lines = preg_split('/\R/u', $markdown) ?: [];
        $paragraph = [];
        $code = [];
        $inCode = false;

        $lineCount = count($lines);
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];

            if (str_starts_with(trim($line), '```')) {
                if ($inCode) {
                    $blocks[] = [
                        'type' => 'code',
                        'data' => ['code' => implode("\n", $code)],
                    ];
                    $code = [];
                    $inCode = false;
                    continue;
                }

                $this->pushParagraph($blocks, $paragraph);
                $inCode = true;
                continue;
            }

            if ($inCode) {
                $code[] = $line;
                continue;
            }

            $trimmed = trim($line);
            if ($trimmed === '') {
                $this->pushParagraph($blocks, $paragraph);
                continue;
            }

            if (
                $this->isMarkdownTableRow($trimmed)
                && $i + 1 < $lineCount
                && $this->isMarkdownTableSeparator(trim($lines[$i + 1]))
            ) {
                $this->pushParagraph($blocks, $paragraph);

                $rows = [$this->markdownTableRowToCells($trimmed)];
                $i++; // Skip the separator row.

                while ($i + 1 < $lineCount) {
                    $next = trim($lines[$i + 1]);
                    if (
                        !$this->isMarkdownTableRow($next)
                        || $this->isMarkdownTableSeparator($next)
                    ) {
                        break;
                    }

                    $rows[] = $this->markdownTableRowToCells($next);
                    $i++;
                }

                $this->pushMarkdownTable($blocks, $rows);
                continue;
            }

            if (preg_match('/^(#{1,3})\s+(.+)$/u', $trimmed, $match)) {
                $this->pushParagraph($blocks, $paragraph);
                $blocks[] = [
                    'type' => 'header',
                    'data' => [
                        'text' => $this->markdownInlineToHtml($match[2]),
                        'level' => strlen($match[1]),
                    ],
                ];
                continue;
            }

            if (preg_match('/^>\s?(.+)$/u', $trimmed, $match)) {
                $this->pushParagraph($blocks, $paragraph);
                $blocks[] = [
                    'type' => 'quote',
                    'data' => [
                        'text' => $this->markdownInlineToHtml($match[1]),
                        'caption' => '',
                        'alignment' => 'left',
                    ],
                ];
                continue;
            }

            if (preg_match('/^- \[( |x|X)\]\s+(.+)$/u', $trimmed, $match)) {
                $this->pushParagraph($blocks, $paragraph);
                $blocks[] = [
                    'type' => 'checklist',
                    'data' => [
                        'items' => [[
                            'text' => $this->markdownInlineToHtml($match[2]),
                            'checked' => strtolower($match[1]) === 'x',
                        ]],
                    ],
                ];
                continue;
            }

            if (preg_match('/^[-*]\s+(.+)$/u', $trimmed, $match)) {
                $this->pushParagraph($blocks, $paragraph);
                $blocks[] = [
                    'type' => 'list',
                    'data' => [
                        'style' => 'unordered',
                        'items' => [$this->markdownInlineToHtml($match[1])],
                    ],
                ];
                continue;
            }

            if (preg_match('/^\d+\.\s+(.+)$/u', $trimmed, $match)) {
                $this->pushParagraph($blocks, $paragraph);
                $blocks[] = [
                    'type' => 'list',
                    'data' => [
                        'style' => 'ordered',
                        'items' => [$this->markdownInlineToHtml($match[1])],
                    ],
                ];
                continue;
            }

            $paragraph[] = $trimmed;
        }

        if ($inCode) {
            $blocks[] = [
                'type' => 'code',
                'data' => ['code' => implode("\n", $code)],
            ];
        }

        $this->pushParagraph($blocks, $paragraph);

        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => $this->mergeAdjacentListBlocks($blocks),
            'version' => '2.0.0',
        ];
    }

    public function editorValueToMarkdown(mixed $editorValue): string
    {
        $blocks = $this->extractBlocks($this->normalizeEditorValue($editorValue));
        $parts = [];

        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }

            $type = (string) ($block['type'] ?? '');
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            $markdown = match ($type) {
                'header' => $this->headerToMarkdown($data),
                'list' => $this->listToMarkdown($data),
                'checklist' => $this->checklistToMarkdown($data),
                'quote' => $this->quoteToMarkdown($data),
                'code' => $this->codeToMarkdown($data),
                'table' => $this->tableToMarkdown($data),
                'delimiter' => '---',
                'paragraph' => $this->inlineHtmlToMarkdown((string) ($data['text'] ?? '')),
                default => $this->inlineHtmlToMarkdown((string) ($data['text'] ?? '')),
            };

            if (trim($markdown) !== '') {
                $parts[] = trim($markdown);
            }
        }

        return trim(implode("\n\n", $parts));
    }

    public function ensureEditorValue(mixed $editorValue, ?string $markdown): array
    {
        $markdown = (string) $markdown;

        if ($editorValue !== null) {
            $normalized = $this->normalizeEditorValue($editorValue);
            if (($normalized['blocks'] ?? []) !== [] || trim($markdown) === '') {
                return $normalized;
            }
        }

        return $this->markdownToEditorValue($markdown);
    }

    public function normalizeEditorValue(mixed $editorValue): array
    {
        $editorValue = $this->coerceArray($editorValue) ?? [];
        $blocks = [];

        foreach ($this->extractBlocks($editorValue) as $block) {
            $normalized = $this->normalizeBlock($block);
            if ($normalized !== null) {
                $blocks[] = $normalized;
            }
        }

        return [
            'time' => (int) ($editorValue['time'] ?? floor(microtime(true) * 1000)),
            'blocks' => $this->mergeAdjacentListBlocks($blocks),
            'version' => (string) ($editorValue['version'] ?? '2.0.0'),
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     * @param array<int,string> $paragraph
     */
    private function pushParagraph(array &$blocks, array &$paragraph): void
    {
        if ($paragraph === []) {
            return;
        }

        $blocks[] = [
            'type' => 'paragraph',
            'data' => ['text' => $this->markdownInlineToHtml(implode(' ', $paragraph))],
        ];
        $paragraph = [];
    }

    /**
     * @param array<int,array<int,string>> $rows
     */
    private function pushMarkdownTable(array &$blocks, array $rows): void
    {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => $row !== []
        ));

        if ($rows === []) {
            return;
        }

        $columnCount = max(array_map('count', $rows));
        if ($columnCount <= 0) {
            return;
        }

        $content = [];
        foreach ($rows as $row) {
            $row = array_pad($row, $columnCount, '');
            $content[] = array_map(
                fn(string $cell): string => $this->markdownInlineToHtml($cell),
                array_slice($row, 0, $columnCount)
            );
        }

        $blocks[] = [
            'type' => 'table',
            'data' => ['content' => $content],
        ];
    }

    private function isMarkdownTableRow(string $line): bool
    {
        if (!str_contains($line, '|')) {
            return false;
        }

        return count($this->markdownTableRowToCells($line)) >= 2;
    }

    private function isMarkdownTableSeparator(string $line): bool
    {
        if (!$this->isMarkdownTableRow($line)) {
            return false;
        }

        $cells = $this->markdownTableRowToCells($line);
        foreach ($cells as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', trim($cell))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int,string>
     */
    private function markdownTableRowToCells(string $line): array
    {
        $line = trim($line);
        $line = trim($line, '|');
        $cells = preg_split('/(?<!\\\\)\|/u', $line) ?: [];

        return array_map(
            static fn(string $cell): string => trim(str_replace('\\|', '|', $cell)),
            $cells
        );
    }

    private function markdownInlineToHtml(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $text) ?? $text;
        $text = preg_replace('/\*(.+?)\*/u', '<i>$1</i>', $text) ?? $text;
        $text = preg_replace('/`(.+?)`/u', '<code>$1</code>', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/u', '<a href="$2">$1</a>', $text) ?? $text;

        return $text;
    }

    private function inlineHtmlToMarkdown(string $html): string
    {
        $text = $html;
        $text = preg_replace('/<\s*(strong|b)\s*>(.*?)<\s*\/\s*\1\s*>/isu', '**$2**', $text) ?? $text;
        $text = preg_replace('/<\s*(em|i)\s*>(.*?)<\s*\/\s*\1\s*>/isu', '*$2*', $text) ?? $text;
        $text = preg_replace('/<\s*(s|strike|del)\s*>(.*?)<\s*\/\s*\1\s*>/isu', '~~$2~~', $text) ?? $text;
        $text = preg_replace('/<\s*u\s*>(.*?)<\s*\/\s*u\s*>/isu', '<u>$1</u>', $text) ?? $text;
        $text = preg_replace('/<\s*code\s*>(.*?)<\s*\/\s*code\s*>/isu', '`$1`', $text) ?? $text;
        $text = preg_replace('/<\s*mark\b[^>]*>(.*?)<\s*\/\s*mark\s*>/isu', '==$1==', $text) ?? $text;
        $text = preg_replace('/<\s*a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\s*\/\s*a\s*>/isu', '[$2]($1)', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/iu', "\n", $text) ?? $text;
        $text = strip_tags($text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function headerToMarkdown(array $data): string
    {
        $level = min(3, max(1, (int) ($data['level'] ?? 2)));
        return str_repeat('#', $level) . ' ' . $this->inlineHtmlToMarkdown((string) ($data['text'] ?? ''));
    }

    private function listToMarkdown(array $data): string
    {
        $ordered = ($data['style'] ?? null) === 'ordered';
        $items = $this->normalizeListItems($data['items'] ?? []);
        $lines = [];

        foreach ($items as $index => $item) {
            $prefix = $ordered ? ($index + 1) . '. ' : '- ';
            $lines[] = $prefix . $this->inlineHtmlToMarkdown($item);
        }

        return implode("\n", $lines);
    }

    private function checklistToMarkdown(array $data): string
    {
        $lines = [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $checked = ($item['checked'] ?? false) ? 'x' : ' ';
                $text = $this->inlineHtmlToMarkdown((string) ($item['text'] ?? ''));
            } else {
                $checked = ' ';
                $text = $this->inlineHtmlToMarkdown((string) $item);
            }

            $lines[] = '- [' . $checked . '] ' . $text;
        }

        return implode("\n", $lines);
    }

    private function quoteToMarkdown(array $data): string
    {
        $text = $this->inlineHtmlToMarkdown((string) ($data['text'] ?? ''));
        $caption = $this->inlineHtmlToMarkdown((string) ($data['caption'] ?? ''));
        $lines = array_map(fn(string $line) => '> ' . $line, preg_split('/\R/u', $text) ?: []);

        if ($caption !== '') {
            $lines[] = '> - ' . $caption;
        }

        return implode("\n", $lines);
    }

    private function codeToMarkdown(array $data): string
    {
        return "```\n" . rtrim((string) ($data['code'] ?? '')) . "\n```";
    }

    private function tableToMarkdown(array $data): string
    {
        $rows = is_array($data['content'] ?? null) ? $data['content'] : [];
        if ($rows === []) {
            return '';
        }

        $normalized = array_map(
            fn($row) => array_map(
                fn($cell) => str_replace('|', '\\|', $this->inlineHtmlToMarkdown((string) $cell)),
                is_array($row) ? $row : []
            ),
            $rows
        );

        $header = array_shift($normalized) ?: [];
        if ($header === []) {
            return '';
        }

        $lines = [
            '| ' . implode(' | ', $header) . ' |',
            '| ' . implode(' | ', array_fill(0, count($header), '---')) . ' |',
        ];

        foreach ($normalized as $row) {
            $row = array_pad($row, count($header), '');
            $lines[] = '| ' . implode(' | ', array_slice($row, 0, count($header))) . ' |';
        }

        return implode("\n", $lines);
    }

    private function extractBlocks(mixed $editorValue): array
    {
        $editorValue = $this->coerceArray($editorValue);

        if ($editorValue === null) {
            return [];
        }

        if (isset($editorValue['blocks']) && is_array($editorValue['blocks'])) {
            return $editorValue['blocks'];
        }

        return array_is_list($editorValue) ? $editorValue : [];
    }

    private function coerceArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->coerceNestedValue($item), $value);
        }

        if (is_object($value)) {
            return $this->coerceArray(get_object_vars($value));
        }

        return null;
    }

    private function coerceNestedValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn(mixed $item): mixed => $this->coerceNestedValue($item), $value);
        }

        if (is_object($value)) {
            return $this->coerceArray($value);
        }

        return $value;
    }

    private function normalizeBlock(mixed $block): ?array
    {
        if (!is_array($block)) {
            return null;
        }

        $type = (string) ($block['type'] ?? '');
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        $normalized = [
            'type' => $type,
            'data' => $data,
        ];

        if (isset($block['id']) && is_string($block['id']) && $block['id'] !== '') {
            $normalized['id'] = $block['id'];
        }

        return match ($type) {
            'paragraph' => $this->normalizeTextBlock($normalized, 'text'),
            'header' => $this->normalizeHeaderBlock($normalized),
            'list' => $this->normalizeListBlock($normalized),
            'checklist' => $this->normalizeChecklistBlock($normalized),
            'quote' => $this->normalizeQuoteBlock($normalized),
            'code' => $this->normalizeCodeBlock($normalized),
            'table' => $this->normalizeTableBlock($normalized),
            'delimiter' => $normalized,
            default => null,
        };
    }

    private function normalizeTextBlock(array $block, string $key): ?array
    {
        $text = (string) ($block['data'][$key] ?? '');
        if ($this->isBlankInline($text)) {
            return null;
        }

        $block['data'][$key] = $text;
        return $block;
    }

    private function normalizeHeaderBlock(array $block): ?array
    {
        $block = $this->normalizeTextBlock($block, 'text');
        if ($block === null) {
            return null;
        }

        $block['data']['level'] = min(3, max(1, (int) ($block['data']['level'] ?? 2)));
        return $block;
    }

    private function normalizeListBlock(array $block): ?array
    {
        $items = $this->normalizeEditorListItems($block['data']['items'] ?? []);
        if ($items === []) {
            return null;
        }

        $rawMeta = is_array($block['data']['meta'] ?? null) ? $block['data']['meta'] : [];
        $style = ($block['data']['style'] ?? null) === 'ordered'
            ? 'ordered'
            : 'unordered';
        $block['data'] = [
            'style' => $style,
            'items' => $items,
        ];

        if ($style === 'ordered') {
            $block['data']['meta'] = [
                'start' => max(1, (int) ($rawMeta['start'] ?? 1)),
                'counterType' => is_string($rawMeta['counterType'] ?? null)
                    ? $rawMeta['counterType']
                    : 'numeric',
            ];
        }

        return $block;
    }

    private function normalizeChecklistBlock(array $block): ?array
    {
        $items = is_array($block['data']['items'] ?? null) ? $block['data']['items'] : [];
        $normalized = [];

        foreach ($items as $item) {
            $text = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
            if ($this->isBlankInline($text)) {
                continue;
            }

            $normalized[] = [
                'text' => $text,
                'checked' => is_array($item) && (bool) ($item['checked'] ?? false),
            ];
        }

        if ($normalized === []) {
            return null;
        }

        $block['data']['items'] = $normalized;
        return $block;
    }

    private function normalizeQuoteBlock(array $block): ?array
    {
        $text = (string) ($block['data']['text'] ?? '');
        $caption = (string) ($block['data']['caption'] ?? '');
        if ($this->isBlankInline($text) && $this->isBlankInline($caption)) {
            return null;
        }

        $block['data']['text'] = $text;
        $block['data']['caption'] = $caption;
        $block['data']['alignment'] = (string) ($block['data']['alignment'] ?? 'left');

        return $block;
    }

    private function normalizeCodeBlock(array $block): ?array
    {
        $code = (string) ($block['data']['code'] ?? '');
        if (trim($code) === '') {
            return null;
        }

        $block['data']['code'] = $code;
        return $block;
    }

    private function normalizeTableBlock(array $block): ?array
    {
        $rows = is_array($block['data']['content'] ?? null) ? $block['data']['content'] : [];
        $normalized = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $normalized[] = array_map(static fn($cell): string => (string) $cell, $row);
        }

        if ($normalized === []) {
            return null;
        }

        $block['data']['content'] = $normalized;
        return $block;
    }

    private function normalizeEditorListItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $normalized = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $content = (string) ($item['content'] ?? $item['text'] ?? '');
                $children = $this->normalizeEditorListItems($item['items'] ?? []);

                if ($this->isBlankInline($content) && $children === []) {
                    continue;
                }

                $normalized[] = [
                    'content' => $content,
                    'items' => $children,
                ];
                continue;
            }

            $content = (string) $item;
            if (!$this->isBlankInline($content)) {
                $normalized[] = [
                    'content' => $content,
                    'items' => [],
                ];
            }
        }

        return $normalized;
    }

    private function isBlankInline(string $html): bool
    {
        return trim($this->inlineHtmlToMarkdown($html)) === '';
    }

    private function normalizeListItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $normalized = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $normalized[] = (string) ($item['content'] ?? $item['text'] ?? '');
                continue;
            }

            $normalized[] = (string) $item;
        }

        return $normalized;
    }

    private function mergeAdjacentListBlocks(array $blocks): array
    {
        $merged = [];

        foreach ($blocks as $block) {
            $previous = $merged[count($merged) - 1] ?? null;
            if (
                is_array($previous)
                && ($previous['type'] ?? null) === 'list'
                && ($block['type'] ?? null) === 'list'
                && ($previous['data']['style'] ?? null) === ($block['data']['style'] ?? null)
            ) {
                $previous['data']['items'] = array_merge(
                    $previous['data']['items'] ?? [],
                    $block['data']['items'] ?? []
                );
                $merged[count($merged) - 1] = $previous;
                continue;
            }

            $merged[] = $block;
        }

        return $merged;
    }
}
