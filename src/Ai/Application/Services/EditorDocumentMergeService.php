<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorDocumentMergeService
{
    public function __construct(
        private ?EditorDocumentFormatter $formatter = null
    ) {
        $this->formatter ??= new EditorDocumentFormatter();
    }

    public function merge(array $base, array $incoming, array $current): array
    {
        $base = $this->formatter->normalizeEditorValue($base);
        $incoming = $this->formatter->normalizeEditorValue($incoming);
        $current = $this->formatter->normalizeEditorValue($current);

        $baseBlocks = $this->indexBlocks($base['blocks'] ?? []);
        $incomingBlocks = $this->indexBlocks($incoming['blocks'] ?? []);
        $currentBlocks = $this->indexBlocks($current['blocks'] ?? []);

        [$merged, $conflicts] = $this->reconcileBlocks(
            $baseBlocks,
            $incomingBlocks,
            $currentBlocks,
        );

        if ($conflicts !== []) {
            return [
                'status' => 'conflict',
                'merged' => $current,
                'conflicts' => $conflicts,
            ];
        }

        $ordered = $this->orderMergedBlocks($merged, $incomingBlocks, $currentBlocks);

        return [
            'status' => 'merged',
            'merged' => [
                'time' => (int) floor(microtime(true) * 1000),
                'blocks' => array_values($ordered),
                'version' => (string) ($incoming['version'] ?? $current['version'] ?? '2.0.0'),
            ],
            'conflicts' => [],
        ];
    }

    /**
     * @return array{0:array<string,array<string,mixed>>,1:array<int,array<string,mixed>>}
     */
    private function reconcileBlocks(
        array $baseBlocks,
        array $incomingBlocks,
        array $currentBlocks,
    ): array {
        $merged = $currentBlocks['map'];
        $conflicts = [];
        $localKeys = array_values(array_unique(array_merge(
            $incomingBlocks['keys'],
            $baseBlocks['keys']
        )));

        foreach ($localKeys as $key) {
            $this->applyLocalChange(
                $key,
                $baseBlocks['map'][$key] ?? null,
                $incomingBlocks['map'][$key] ?? null,
                $currentBlocks['map'][$key] ?? null,
                $merged,
                $conflicts,
            );
        }

        return [$merged, $conflicts];
    }

    private function applyLocalChange(
        string $key,
        ?array $baseBlock,
        ?array $incomingBlock,
        ?array $currentBlock,
        array &$merged,
        array &$conflicts,
    ): void {
        if ($this->sameBlock($baseBlock, $incomingBlock)) {
            return;
        }

        if ($incomingBlock === null) {
            $this->applyDeletion(
                $key,
                $baseBlock,
                $currentBlock,
                $merged,
                $conflicts,
            );
            return;
        }

        if ($this->hasMergeConflict($baseBlock, $incomingBlock, $currentBlock)) {
            $conflicts[] = $this->conflict($key, $baseBlock, $incomingBlock, $currentBlock);
            return;
        }

        $merged[$key] = $incomingBlock;
    }

    private function applyDeletion(
        string $key,
        ?array $baseBlock,
        ?array $currentBlock,
        array &$merged,
        array &$conflicts,
    ): void {
        if (!$this->sameBlock($baseBlock, $currentBlock)) {
            $conflicts[] = $this->conflict($key, $baseBlock, null, $currentBlock);
            return;
        }

        unset($merged[$key]);
    }

    private function hasMergeConflict(
        ?array $baseBlock,
        array $incomingBlock,
        ?array $currentBlock,
    ): bool {
        if ($baseBlock !== null) {
            return !$this->sameBlock($baseBlock, $currentBlock)
                && !$this->sameBlock($incomingBlock, $currentBlock);
        }

        return $currentBlock !== null && !$this->sameBlock($incomingBlock, $currentBlock);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function orderMergedBlocks(
        array $merged,
        array $incomingBlocks,
        array $currentBlocks,
    ): array {
        $ordered = [];
        $seen = [];
        $this->appendKnownBlocks($incomingBlocks['keys'], $merged, $seen, $ordered);
        $this->appendKnownBlocks($currentBlocks['keys'], $merged, $seen, $ordered);

        foreach ($merged as $key => $block) {
            if (!isset($seen[$key])) {
                $ordered[] = $block;
            }
        }

        return $ordered;
    }

    private function appendKnownBlocks(
        array $keys,
        array $merged,
        array &$seen,
        array &$ordered,
    ): void {
        foreach ($keys as $key) {
            if (isset($seen[$key]) || !isset($merged[$key])) {
                continue;
            }

            $ordered[] = $merged[$key];
            $seen[$key] = true;
        }
    }

    private function indexBlocks(array $blocks): array
    {
        $map = [];
        $keys = [];

        foreach (array_values($blocks) as $index => $block) {
            if (!is_array($block)) {
                continue;
            }

            $key = $this->blockKey($block, $index);
            $map[$key] = $block;
            $keys[] = $key;
        }

        return [
            'map' => $map,
            'keys' => $keys,
        ];
    }

    private function blockKey(array $block, int|string $index): string
    {
        $blockId = $block['id'] ?? null;
        if (is_string($blockId) && trim($blockId) !== '') {
            return 'id:' . trim($blockId);
        }

        return 'index:' . $index;
    }

    private function sameBlock(?array $left, ?array $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return json_encode($this->sortForCompare($left)) === json_encode($this->sortForCompare($right));
    }

    private function sortForCompare(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn(mixed $item): mixed => $this->sortForCompare($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->sortForCompare($item);
        }

        return $value;
    }

    private function conflict(
        string $key,
        ?array $base,
        ?array $local,
        ?array $remote
    ): array {
        return [
            'block_id' => str_starts_with($key, 'id:') ? substr($key, 3) : $key,
            'excerpt' => $this->excerpt($local ?? $remote ?? $base),
            'base' => $base,
            'local' => $local,
            'remote' => $remote,
        ];
    }

    private function excerpt(?array $block): string
    {
        if ($block === null) {
            return '';
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $text = match ((string) ($block['type'] ?? '')) {
            'code' => (string) ($data['code'] ?? ''),
            'list' => implode(' ', array_map(
                fn(mixed $item): string => $this->listItemText($item),
                is_array($data['items'] ?? null) ? $data['items'] : []
            )),
            'checklist' => implode(' ', array_map(
                fn(mixed $item): string => $this->checklistItemText($item),
                is_array($data['items'] ?? null) ? $data['items'] : []
            )),
            default => (string) ($data['text'] ?? $data['caption'] ?? ''),
        };

        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return substr($text, 0, 180);
    }

    private function listItemText(mixed $item): string
    {
        if (!is_array($item)) {
            return (string) $item;
        }

        return (string) ($item['content'] ?? ($item['text'] ?? ''));
    }

    private function checklistItemText(mixed $item): string
    {
        return is_array($item)
            ? (string) ($item['text'] ?? '')
            : (string) $item;
    }
}
