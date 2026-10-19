<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorMarkdownParser
{
    public function __construct(
        private EditorInlineMarkupConverter $inlineMarkup,
        private EditorValueNormalizer $normalizer,
    ) {
    }

    public function parse(?string $markdown): array
    {
        $markdown = trim((string) $markdown);
        if ($markdown === '') {
            return $this->normalizer->blank();
        }

        $lines = preg_split('/\R/u', $markdown) ?: [];
        $state = new EditorMarkdownParseState($this->inlineMarkup);

        for ($lineIndex = 0, $lineCount = count($lines); $lineIndex < $lineCount; $lineIndex++) {
            $line = $lines[$lineIndex];
            if ($state->consumeFence($line)) {
                continue;
            }

            if ($state->isInsideCode()) {
                $state->appendCode($line);
                continue;
            }

            $trimmed = trim($line);
            if ($trimmed === '') {
                $state->flushParagraph();
                continue;
            }

            $tableEnd = $this->consumeTable($lines, $lineIndex, $state);
            if ($tableEnd !== null) {
                $lineIndex = $tableEnd;
                continue;
            }

            $block = $this->standaloneBlock($trimmed);
            if ($block !== null) {
                $state->pushBlock($block);
                continue;
            }

            $state->appendParagraph($trimmed);
        }

        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => $this->normalizer->mergeAdjacentListBlocks($state->finish()),
            'version' => '2.0.0',
        ];
    }

    private function consumeTable(
        array $lines,
        int $lineIndex,
        EditorMarkdownParseState $state,
    ): ?int {
        $line = trim((string) ($lines[$lineIndex] ?? ''));
        $separator = trim((string) ($lines[$lineIndex + 1] ?? ''));
        if (!$this->isMarkdownTableRow($line) || !$this->isMarkdownTableSeparator($separator)) {
            return null;
        }

        $rows = [$this->markdownTableRowToCells($line)];
        $lineIndex++;
        $lineCount = count($lines);
        while ($lineIndex + 1 < $lineCount) {
            $next = trim($lines[$lineIndex + 1]);
            if (!$this->isMarkdownTableRow($next) || $this->isMarkdownTableSeparator($next)) {
                break;
            }

            $rows[] = $this->markdownTableRowToCells($next);
            $lineIndex++;
        }

        $table = $this->tableBlock($rows);
        if ($table !== null) {
            $state->pushBlock($table);
        }

        return $lineIndex;
    }

    private function standaloneBlock(string $line): ?array
    {
        if (preg_match('/^(#{1,3})\s+(.+)$/u', $line, $match)) {
            return [
                'type' => 'header',
                'data' => [
                    'text' => $this->inlineMarkup->markdownToHtml($match[2]),
                    'level' => strlen($match[1]),
                ],
            ];
        }

        if (preg_match('/^>\s?(.+)$/u', $line, $match)) {
            return [
                'type' => 'quote',
                'data' => [
                    'text' => $this->inlineMarkup->markdownToHtml($match[1]),
                    'caption' => '',
                    'alignment' => 'left',
                ],
            ];
        }

        if (preg_match('/^- \[( |x|X)\]\s+(.+)$/u', $line, $match)) {
            return [
                'type' => 'checklist',
                'data' => [
                    'items' => [[
                        'text' => $this->inlineMarkup->markdownToHtml($match[2]),
                        'checked' => strtolower($match[1]) === 'x',
                    ]],
                ],
            ];
        }

        if (preg_match('/^[-*]\s+(.+)$/u', $line, $match)) {
            return $this->listBlock('unordered', $match[1]);
        }

        if (preg_match('/^\d+\.\s+(.+)$/u', $line, $match)) {
            return $this->listBlock('ordered', $match[1]);
        }

        return null;
    }

    private function listBlock(string $style, string $text): array
    {
        return [
            'type' => 'list',
            'data' => [
                'style' => $style,
                'items' => [$this->inlineMarkup->markdownToHtml($text)],
            ],
        ];
    }

    private function tableBlock(array $rows): ?array
    {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => $row !== []
        ));
        if ($rows === []) {
            return null;
        }

        $columnCount = max(array_map('count', $rows));
        if ($columnCount <= 0) {
            return null;
        }

        $content = [];
        foreach ($rows as $row) {
            $content[] = array_map(
                fn(string $cell): string => $this->inlineMarkup->markdownToHtml($cell),
                array_slice(array_pad($row, $columnCount, ''), 0, $columnCount)
            );
        }

        return [
            'type' => 'table',
            'data' => ['content' => $content],
        ];
    }

    private function isMarkdownTableRow(string $line): bool
    {
        return str_contains($line, '|')
            && count($this->markdownTableRowToCells($line)) >= 2;
    }

    private function isMarkdownTableSeparator(string $line): bool
    {
        if (!$this->isMarkdownTableRow($line)) {
            return false;
        }

        foreach ($this->markdownTableRowToCells($line) as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', trim($cell))) {
                return false;
            }
        }

        return true;
    }

    private function markdownTableRowToCells(string $line): array
    {
        $cells = preg_split('/(?<!\\\\)\|/u', trim(trim($line), '|')) ?: [];

        return array_map(
            static fn(string $cell): string => trim(str_replace('\\|', '|', $cell)),
            $cells
        );
    }
}
