<?php

declare(strict_types=1);

namespace WorkFolder\Application\WorkSystems;

use InvalidArgumentException;

final class WorkSystemBlueprintValidator
{
    public const VERSION = 'work_system.blueprint.v1';
    private const MAX_BLOCKS = 80;
    private const MAX_TEXT = 3000;
    private const DEFAULT_PHASE_KEY = 'general_phase';
    /** Levels of phases below the root: phase, sub-phase, sub-sub-phase. */
    public const MAX_PHASE_DEPTH = 3;

    public function __construct(
        private BlockRegistry $registry
    ) {
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function validate(array $payload): array
    {
        $version = $this->optionalString($payload['version'] ?? self::VERSION, 80) ?: self::VERSION;
        if ($version !== self::VERSION) {
            throw new InvalidArgumentException(sprintf('Unsupported blueprint version "%s".', $version));
        }

        $title = $this->string($payload['title'] ?? '', 'title', 255);
        $root = $this->rootPayload($payload['root'] ?? [], $title);
        $blocks = $this->blocks($payload['blocks'] ?? []);

        return [
            'version' => self::VERSION,
            'title' => $title,
            'summary' => $this->optionalString($payload['summary'] ?? '', 1000),
            'profile' => $this->optionalString($payload['profile'] ?? '', 255),
            'root' => $root,
            'blocks' => $blocks,
        ];
    }

    /**
     * @param mixed $value
     * @return array{type:string,name:string,summary:string}
     */
    private function rootPayload(mixed $value, string $fallbackTitle): array
    {
        if (!is_array($value)) {
            $value = [];
        }

        return [
            'type' => BlockRegistry::SYSTEM_ROOT,
            'name' => $this->optionalString($value['name'] ?? '', 255) ?: $fallbackTitle,
            'summary' => $this->optionalString($value['summary'] ?? '', 1000),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function blocks(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('blocks must be an array.');
        }

        if (count($value) > self::MAX_BLOCKS) {
            throw new InvalidArgumentException('blueprint contains too many blocks.');
        }

        $blocks = [];
        $keys = [];

        foreach ($value as $index => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('blocks must contain objects.');
            }

            $type = $this->string($item['type'] ?? '', 'blocks.type', 80);
            if (!$this->registry->has($type) || $type === BlockRegistry::SYSTEM_ROOT) {
                throw new InvalidArgumentException(sprintf('Unsupported block type "%s".', $type));
            }

            $key = $this->uniqueKey(
                $this->optionalString($item['key'] ?? '', 120) ?: $type . '_' . ((int) $index + 1),
                $keys
            );

            $blocks[] = [
                'key' => $key,
                'type' => $type,
                'title' => $this->string($item['title'] ?? '', 'blocks.title', 255),
                'description' => $this->optionalString($item['description'] ?? $item['body'] ?? '', self::MAX_TEXT),
                'parent_key' => $this->optionalString($item['parent_key'] ?? '', 120),
                'due_at' => $this->optionalString($item['due_at'] ?? '', 80),
                'items' => $this->stringList($item['items'] ?? []),
                'metadata' => is_array($item['metadata'] ?? null) ? $item['metadata'] : [],
            ];
        }

        return $this->normalizeParentage($blocks);
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     * @return array<int,array<string,mixed>>
     */
    private function normalizeParentage(array $blocks): array
    {
        $phaseKeys = [];
        $phaseTitles = [];
        foreach ($blocks as $block) {
            if ($block['type'] === BlockRegistry::PHASE) {
                $phaseKeys[$block['key']] = true;
                $phaseTitles[mb_strtolower($block['title'])] ??= $block['key'];
            }
        }
        // Un parent désigné par le titre de la phase plutôt que par sa clé
        // (l'agent l'a fait le 17/09) rejoint cette phase au lieu de « General ».
        foreach ($blocks as $i => $block) {
            if ($block['parent_key'] !== '' && !isset($phaseKeys[$block['parent_key']]) && isset($phaseTitles[mb_strtolower($block['parent_key'])])) {
                $blocks[$i]['parent_key'] = $phaseTitles[mb_strtolower($block['parent_key'])];
            }
        }

        $needsDefaultPhase = false;
        foreach ($blocks as $block) {
            if (
                in_array($block['type'], $this->registry->taskBackedTypes(), true)
                && !isset($phaseKeys[$block['parent_key']])
            ) {
                $needsDefaultPhase = true;
                break;
            }
        }

        if ($needsDefaultPhase && !isset($phaseKeys[self::DEFAULT_PHASE_KEY])) {
            array_unshift($blocks, [
                'key' => self::DEFAULT_PHASE_KEY,
                'type' => BlockRegistry::PHASE,
                'title' => 'General',
                'description' => 'General workstream created for ungrouped actions.',
                'parent_key' => '',
                'due_at' => '',
                'items' => [],
                'metadata' => ['generated_default' => true],
            ]);
            $phaseKeys[self::DEFAULT_PHASE_KEY] = true;
        }

        $blocks = array_map(function (array $block) use ($phaseKeys): array {
            if ($block['type'] === BlockRegistry::PHASE) {
                // A phase under another phase becomes a subfolder of it.
                $block['parent_key'] = isset($phaseKeys[$block['parent_key']]) && $block['parent_key'] !== $block['key']
                    ? $block['parent_key']
                    : '';
            } elseif (in_array($block['type'], $this->registry->taskBackedTypes(), true)) {
                $block['parent_key'] = isset($phaseKeys[$block['parent_key']])
                    ? $block['parent_key']
                    : self::DEFAULT_PHASE_KEY;
            } elseif (in_array($block['type'], $this->registry->itemBackedTypes(), true)) {
                $block['parent_key'] = isset($phaseKeys[$block['parent_key']])
                    ? $block['parent_key']
                    : '';
            } else {
                $block['parent_key'] = '';
            }

            return $block;
        }, $blocks);

        return $this->orderPhaseTree($blocks);
    }

    /**
     * Puts each phase right after its parent, depth first, so that folders
     * are created parents first and the draft reads as a tree. A cycle or a
     * phase deeper than MAX_PHASE_DEPTH is attached to the deepest allowed
     * ancestor instead. Other blocks keep their order, after the phases.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return array<int,array<string,mixed>>
     */
    private function orderPhaseTree(array $blocks): array
    {
        $phases = [];
        $others = [];
        foreach ($blocks as $block) {
            if ($block['type'] === BlockRegistry::PHASE) {
                $phases[$block['key']] = $block;
            } else {
                $others[] = $block;
            }
        }

        // Ancestors of each phase, nearest first; a cycle ends the chain.
        $chains = [];
        foreach ($phases as $key => $phase) {
            $chain = [];
            $parent = $phase['parent_key'];
            for (; $parent !== '' && isset($phases[$parent]); $parent = $phases[$parent]['parent_key']) {
                if ($parent === $key || in_array($parent, $chain, true)) {
                    $chain = [];
                    break;
                }
                $chain[] = $parent;
            }
            $chains[$key] = $chain;
        }

        foreach ($phases as $key => $phase) {
            $chain = $chains[$key];
            if ($chain === []) {
                $phases[$key]['parent_key'] = '';
            } elseif (count($chain) >= self::MAX_PHASE_DEPTH) {
                // Too deep: hang it under the ancestor at the last allowed level.
                $phases[$key]['parent_key'] = $chain[count($chain) - self::MAX_PHASE_DEPTH + 1];
            }
        }

        $children = [];
        foreach ($phases as $key => $phase) {
            $children[$phase['parent_key']][] = $key;
        }

        $ordered = [];
        $visit = function (string $parent) use (&$visit, &$ordered, $children, $phases): void {
            foreach ($children[$parent] ?? [] as $key) {
                $ordered[] = $phases[$key];
                $visit($key);
            }
        };
        $visit('');

        return [...$ordered, ...$others];
    }

    /**
     * @param array<string,bool> $existing
     */
    private function uniqueKey(string $value, array &$existing): string
    {
        $key = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_:-]+/', '_', $value), '_'));
        $key = $key !== '' ? $key : 'block';
        $candidate = $key;
        $suffix = 2;

        while (isset($existing[$candidate])) {
            $candidate = $key . '_' . $suffix;
            $suffix++;
        }

        $existing[$candidate] = true;
        return $candidate;
    }

    private function string(mixed $value, string $path, int $maxLength): string
    {
        $value = $this->optionalString($value, $maxLength);
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty string.', $path));
        }

        return $value;
    }

    private function optionalString(mixed $value, int $maxLength): string
    {
        if ($value === null) {
            return '';
        }

        if (!is_scalar($value)) {
            throw new InvalidArgumentException('Expected a string value.');
        }

        $text = trim(preg_replace('/\s+/', ' ', (string) $value) ?: '');

        if (strlen($text) > $maxLength) {
            return rtrim(substr($text, 0, $maxLength - 1)) . '...';
        }

        return $text;
    }

    /**
     * @return array<int,string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                continue;
            }

            $text = $this->optionalString($item, 500);
            if ($text !== '') {
                $items[] = $text;
            }
        }

        return array_values(array_unique($items));
    }
}
