<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorValueNormalizer
{
    public function __construct(
        private EditorBlockNormalizer $blocks,
    ) {
    }

    public function blank(): array
    {
        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => [],
            'version' => '2.0.0',
        ];
    }

    public function normalize(mixed $editorValue): array
    {
        $editorValue = $this->coerceArray($editorValue) ?? [];
        $blocks = [];

        foreach ($this->extractBlocks($editorValue) as $block) {
            $normalized = $this->blocks->normalize($block);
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

    public function extractBlocks(mixed $editorValue): array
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

    public function mergeAdjacentListBlocks(array $blocks): array
    {
        $merged = [];

        foreach ($blocks as $block) {
            $lastIndex = count($merged) - 1;
            $previous = $merged[$lastIndex] ?? null;
            if ($this->canMergeLists($previous, $block)) {
                $previous['data']['items'] = array_merge(
                    $previous['data']['items'] ?? [],
                    $block['data']['items'] ?? []
                );
                $merged[$lastIndex] = $previous;
                continue;
            }

            $merged[] = $block;
        }

        return $merged;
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

        return is_object($value) ? $this->coerceArray($value) : $value;
    }

    private function canMergeLists(mixed $previous, mixed $current): bool
    {
        return is_array($previous)
            && is_array($current)
            && ($previous['type'] ?? null) === 'list'
            && ($current['type'] ?? null) === 'list'
            && ($previous['data']['style'] ?? null) === ($current['data']['style'] ?? null);
    }
}
