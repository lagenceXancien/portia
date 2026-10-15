<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorBlockNormalizer
{
    public function __construct(
        private EditorInlineMarkupConverter $inlineMarkup,
    ) {
    }

    public function normalize(mixed $block): ?array
    {
        if (!is_array($block)) {
            return null;
        }

        $type = (string) ($block['type'] ?? '');
        $normalized = [
            'type' => $type,
            'data' => is_array($block['data'] ?? null) ? $block['data'] : [],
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
            'avataworkAsset' => $this->normalizeAssetBlock($normalized),
            // The page's instructions for the AI (e13): read by the AI, never shown to the client.
            'instructions' => $this->normalizeInstructionsBlock($normalized),
            // An action of the page (e14): a request run from the page, not its content.
            'action' => $this->normalizeActionBlock($normalized),
            // A chart of a table of the page (e11): which table, the kind, the columns shown.
            'chart' => $this->normalizeChartBlock($normalized),
            default => null,
        };
    }

    /** Fields a media block keeps, and their longest length. Same list as assetStoredData() in editor-asset-block.js. */
    private const ASSET_TEXT = [
        'block_id' => 100, 'asset_id' => 200, 'library_item_id' => 64, 'asset_type' => 40,
        'presentation_mode' => 20, 'layout' => 40, 'title' => 500, 'caption' => 4000,
        'file_id' => 64, 'cover_file_id' => 64, 'source' => 60,
    ];

    /**
     * A media block of the Library or of a work folder, shared with the
     * Presenter: the fields its card shows, links limited to the web and to
     * this application's own paths.
     */
    private function normalizeInstructionsBlock(array $block): ?array
    {
        // Kept while blank: a block just placed, not yet written, vanished on save (r29).
        $text = mb_substr((string) ($block['data']['text'] ?? ''), 0, 8000);

        $block['data'] = ['text' => $text] + (!empty($block['data']['collapsed']) ? ['collapsed' => true] : []);
        return $block;
    }

    /** Same fields as chartStoredData() in editor-chart-block.js. */
    private function normalizeChartBlock(array $block): ?array
    {
        $source = mb_substr(is_scalar($block['data']['source'] ?? null) ? (string) $block['data']['source'] : '', 0, 100);
        if ($source === '') {
            return null;
        }

        $values = array_slice(array_values(array_filter(
            is_array($block['data']['values'] ?? null) ? $block['data']['values'] : [],
            fn (mixed $column) => is_int($column) && $column >= 0 && $column < 50
        )), 0, 10);
        $kind = in_array($block['data']['kind'] ?? null, ['bar', 'line', 'pie'], true) ? $block['data']['kind'] : 'bar';

        $block['data'] = ['source' => $source, 'kind' => $kind] + ($values !== [] ? ['values' => $values] : []);
        return $block;
    }

    private function normalizeActionBlock(array $block): ?array
    {
        $text = mb_substr((string) ($block['data']['text'] ?? ''), 0, 2000);

        $block['data'] = ['text' => $text];
        return $block;
    }

    private function normalizeAssetBlock(array $block): ?array
    {
        $data = $block['data'];
        $stored = [];

        foreach (self::ASSET_TEXT as $key => $max) {
            $value = is_scalar($data[$key] ?? null) ? mb_substr((string) $data[$key], 0, $max) : '';
            if ($value !== '') {
                $stored[$key] = $value;
            }
        }

        foreach (['thumbnail_url', 'preview_url'] as $key) {
            $url = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
            if (strlen($url) <= 2048 && (preg_match('#^https?://#i', $url) || preg_match('#^/(?!/)#', $url))) {
                $stored[$key] = $url;
            }
        }

        foreach (['width', 'height'] as $key) {
            $size = filter_var($data[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($size !== false) {
                $stored[$key] = $size;
            }
        }

        // The items this block has shown (an edit, a voice isolated): ids only, at most twelve (e10).
        $versions = array_values(array_unique(array_filter(
            array_map('strval', array_filter(is_array($data['versions'] ?? null) ? $data['versions'] : [], 'is_scalar')),
            fn (string $id) => preg_match('/^[0-9a-f-]{36}$/i', $id) === 1
        )));
        if (count($versions) > 1) {
            $stored['versions'] = array_slice($versions, -12);
        }

        if (!isset($stored['asset_id']) && !isset($stored['preview_url']) && !isset($stored['thumbnail_url'])) {
            return null;
        }

        $block['data'] = $stored;
        return $block;
    }

    private function normalizeTextBlock(array $block, string $key): ?array
    {
        $text = (string) ($block['data'][$key] ?? '');
        $hint = trim((string) ($block['data']['hint'] ?? ''));
        unset($block['data']['hint']);
        if ($this->isBlankInline($text)) {
            // A template's empty line keeps its grey hint until it is written in.
            if ($hint === '') {
                return null;
            }

            $block['data'][$key] = '';
            $block['data']['hint'] = $hint;
            return $block;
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
            $normalizedItem = $this->normalizeChecklistItem($item);
            if ($normalizedItem !== null) {
                $normalized[] = $normalizedItem;
            }
        }

        if ($normalized === []) {
            return null;
        }

        $block['data']['items'] = $normalized;
        return $block;
    }

    private function normalizeChecklistItem(mixed $item): ?array
    {
        $text = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
        if ($this->isBlankInline($text)) {
            return null;
        }

        return [
            'text' => $text,
            'checked' => is_array($item) && (bool) ($item['checked'] ?? false),
        ];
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
            if (is_array($row)) {
                $normalized[] = array_map(static fn($cell): string => (string) $cell, $row);
            }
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
            $normalizedItem = $this->normalizeEditorListItem($item);
            if ($normalizedItem !== null) {
                $normalized[] = $normalizedItem;
            }
        }

        return $normalized;
    }

    private function normalizeEditorListItem(mixed $item): ?array
    {
        if (!is_array($item)) {
            $content = (string) $item;
            return $this->isBlankInline($content)
                ? null
                : ['content' => $content, 'items' => []];
        }

        $content = (string) ($item['content'] ?? $item['text'] ?? '');
        $children = $this->normalizeEditorListItems($item['items'] ?? []);
        if ($this->isBlankInline($content) && $children === []) {
            return null;
        }

        return [
            'content' => $content,
            'items' => $children,
        ];
    }

    private function isBlankInline(string $html): bool
    {
        return trim($this->inlineMarkup->htmlToMarkdown($html)) === '';
    }
}
