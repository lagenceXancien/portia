<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorMarkdownSerializer
{
    public function __construct(
        private EditorInlineMarkupConverter $inlineMarkup,
    ) {
    }

    public function serialize(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }

            $markdown = $this->blockToMarkdown($block);
            if (trim($markdown) !== '') {
                $parts[] = trim($markdown);
            }
        }

        return trim(implode("\n\n", $parts));
    }

    private function blockToMarkdown(array $block): string
    {
        $type = (string) ($block['type'] ?? '');
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        return match ($type) {
            'header' => $this->headerToMarkdown($data),
            'list' => $this->listToMarkdown($data),
            'checklist' => $this->checklistToMarkdown($data),
            'quote' => $this->quoteToMarkdown($data),
            'code' => $this->codeToMarkdown($data),
            'table' => $this->tableToMarkdown($data),
            'delimiter' => '---',
            'avataworkAsset' => $this->assetToMarkdown($data),
            // Instructions for the AI are not the page's content (e13).
            'instructions' => '',
            // An action is the page's tooling (e14).
            'action' => '',
            // A chart draws a table that the Markdown already holds (e11).
            'chart' => '',
            default => $this->inlineMarkup->htmlToMarkdown((string) ($data['text'] ?? '')),
        };
    }

    /** A media block: an image shows, anything else is a link to its file. Same as assetMarkdown() in the page. */
    private function assetToMarkdown(array $data): string
    {
        $title = trim(str_replace(['[', ']'], '', (string) ($data['title'] ?? ''))) ?: __('Asset');
        $url = (string) ($data['preview_url'] ?? $data['thumbnail_url'] ?? '');

        if ($url === '') {
            return $title;
        }

        return ($data['asset_type'] ?? '') === 'image' ? '![' . $title . '](' . $url . ')' : '[' . $title . '](' . $url . ')';
    }

    private function headerToMarkdown(array $data): string
    {
        $level = min(3, max(1, (int) ($data['level'] ?? 2)));
        $text = $this->inlineMarkup->htmlToMarkdown((string) ($data['text'] ?? ''));

        // A template's heading not written yet.
        return trim($text) === '' ? '' : str_repeat('#', $level) . ' ' . $text;
    }

    private function listToMarkdown(array $data): string
    {
        $ordered = ($data['style'] ?? null) === 'ordered';
        $lines = [];

        foreach ($this->normalizeListItems($data['items'] ?? []) as $index => $item) {
            $prefix = $ordered ? ($index + 1) . '. ' : '- ';
            $lines[] = $prefix . $this->inlineMarkup->htmlToMarkdown($item);
        }

        return implode("\n", $lines);
    }

    private function checklistToMarkdown(array $data): string
    {
        $lines = [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        foreach ($items as $item) {
            $lines[] = $this->checklistItemToMarkdown($item);
        }

        return implode("\n", $lines);
    }

    private function checklistItemToMarkdown(mixed $item): string
    {
        if (!is_array($item)) {
            return '- [ ] ' . $this->inlineMarkup->htmlToMarkdown((string) $item);
        }

        $checked = ($item['checked'] ?? false) ? 'x' : ' ';
        $text = $this->inlineMarkup->htmlToMarkdown((string) ($item['text'] ?? ''));

        return '- [' . $checked . '] ' . $text;
    }

    private function quoteToMarkdown(array $data): string
    {
        $text = $this->inlineMarkup->htmlToMarkdown((string) ($data['text'] ?? ''));
        $caption = $this->inlineMarkup->htmlToMarkdown((string) ($data['caption'] ?? ''));
        $lines = array_map(
            static fn(string $line): string => '> ' . $line,
            preg_split('/\R/u', $text) ?: []
        );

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
            fn($row): array => array_map(
                fn($cell): string => str_replace(
                    '|',
                    '\\|',
                    $this->inlineMarkup->htmlToMarkdown((string) $cell)
                ),
                is_array($row) ? $row : []
            ),
            $rows
        );
        $header = array_shift($normalized) ?: [];
        if ($header === []) {
            return '';
        }

        return implode("\n", [
            '| ' . implode(' | ', $header) . ' |',
            '| ' . implode(' | ', array_fill(0, count($header), '---')) . ' |',
            ...$this->tableBodyLines($normalized, count($header)),
        ]);
    }

    private function tableBodyLines(array $rows, int $columnCount): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $row = array_pad($row, $columnCount, '');
            $lines[] = '| '
                . implode(' | ', array_slice($row, 0, $columnCount))
                . ' |';
        }

        return $lines;
    }

    private function normalizeListItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        return array_map(
            static fn(mixed $item): string => is_array($item)
                ? (string) ($item['content'] ?? $item['text'] ?? '')
                : (string) $item,
            $items
        );
    }
}
