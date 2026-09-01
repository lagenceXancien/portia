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

        $merged = $currentBlocks['map'];
        $conflicts = [];
        $localKeys = array_values(array_unique(array_merge(
            $incomingBlocks['keys'],
            $baseBlocks['keys']
        )));

        foreach ($localKeys as $key) {
            $baseBlock = $baseBlocks['map'][$key] ?? null;
            $incomingBlock = $incomingBlocks['map'][$key] ?? null;
            $currentBlock = $currentBlocks['map'][$key] ?? null;

            $localChanged = !$this->sameBlock($baseBlock, $incomingBlock);
            if (!$localChanged) {
                continue;
            }

            $remoteChanged = !$this->sameBlock($baseBlock, $currentBlock);

            if ($incomingBlock === null) {
                if ($remoteChanged) {
                    $conflicts[] = $this->conflict($key, $baseBlock, null, $currentBlock);
                    continue;
                }

                unset($merged[$key]);
                continue;
            }

            if (
                $baseBlock !== null
                && $remoteChanged
                && !$this->sameBlock($incomingBlock, $currentBlock)
            ) {
                $conflicts[] = $this->conflict($key, $baseBlock, $incomingBlock, $currentBlock);
                continue;
            }

            if (
                $baseBlock === null
                && $currentBlock !== null
                && !$this->sameBlock($incomingBlock, $currentBlock)
            ) {
                $conflicts[] = $this->conflict($key, $baseBlock, $incomingBlock, $currentBlock);
                continue;
            }

            $merged[$key] = $incomingBlock;
        }

        if ($conflicts !== []) {
            return [
                'status' => 'conflict',
                'merged' => $current,
                'conflicts' => $conflicts,
            ];
        }

        $ordered = [];
        $seen = [];

        foreach ($incomingBlocks['keys'] as $key) {
            if (isset($merged[$key])) {
                $ordered[] = $merged[$key];
                $seen[$key] = true;
            }
        }

        foreach ($currentBlocks['keys'] as $key) {
            if (isset($seen[$key]) || !isset($merged[$key])) {
                continue;
            }

            $ordered[] = $merged[$key];
            $seen[$key] = true;
        }

        foreach ($merged as $key => $block) {
            if (!isset($seen[$key])) {
                $ordered[] = $block;
            }
        }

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
        $id = $block['id'] ?? null;
        if (is_string($id) && trim($id) !== '') {
            return 'id:' . trim($id);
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
                fn(mixed $item): string => is_array($item)
                    ? (string) ($item['content'] ?? $item['text'] ?? '')
                    : (string) $item,
                is_array($data['items'] ?? null) ? $data['items'] : []
            )),
            'checklist' => implode(' ', array_map(
                fn(mixed $item): string => is_array($item)
                    ? (string) ($item['text'] ?? '')
                    : (string) $item,
                is_array($data['items'] ?? null) ? $data['items'] : []
            )),
            default => (string) ($data['text'] ?? $data['caption'] ?? ''),
        };

        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return substr($text, 0, 180);
    }
}
