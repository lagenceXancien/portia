<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\ValueObjects\MemoryKind;

/**
 * Builds the cache-stable static memory index (analogous to MEMORY.md) placed
 * in the cached system prefix when a user has more memories than the verbatim
 * threshold.
 *
 * Includes:
 * - all active pinned memories (up to MAX_PINNED),
 * - active preference/feedback memories (up to MAX_PREFERENCES),
 * - a compact inventory summary of remaining memories so the model knows what
 *   to query via `get_memory`.
 *
 * Ordering is strictly deterministic by memory ID so the static prefix remains
 * byte-identical across turns until the user's memory set actually changes.
 */
final class MemoryIndexPresenter
{
    private const MAX_PINNED = 10;
    private const MAX_PREFERENCES = 6;
    private const MAX_STATIC_CHARS = 3200;

    /**
     * @param list<MemoryEntity> $activeMemories Non-expired memories for the user.
     */
    public function buildStaticIndex(array $activeMemories): ?string
    {
        if ($activeMemories === []) {
            return null;
        }

        $sorted = $activeMemories;
        usort(
            $sorted,
            static fn(MemoryEntity $a, MemoryEntity $b): int =>
                strcmp((string) $a->getId()->getValue(), (string) $b->getId()->getValue())
        );

        $counts = [
            MemoryKind::PREFERENCE->value => 0,
            MemoryKind::FACT->value => 0,
            MemoryKind::PROJECT_STATE->value => 0,
            MemoryKind::REFERENCE->value => 0,
        ];

        $pinned = [];
        $preferences = [];
        $seen = [];

        foreach ($sorted as $memory) {
            $kind = $memory->getKind()->value;
            $counts[$kind]++;
            $id = (string) $memory->getId()->getValue();

            if ($memory->isPinned() && count($pinned) < self::MAX_PINNED) {
                $pinned[] = $memory;
                $seen[$id] = true;
            }
        }

        foreach ($sorted as $memory) {
            $id = (string) $memory->getId()->getValue();
            if (isset($seen[$id])) {
                continue;
            }
            if (
                $memory->getKind() === MemoryKind::PREFERENCE
                && count($preferences) < self::MAX_PREFERENCES
            ) {
                $preferences[] = $memory;
                $seen[$id] = true;
            }
        }

        $lines = [];
        $chars = 0;

        foreach ([...$pinned, ...$preferences] as $memory) {
            $id = (string) $memory->getId()->getValue();
            $text = trim((string) $memory->getContent()->value);
            if ($text === '') {
                continue;
            }

            $tag = $memory->isPinned() ? 'pinned/' . $memory->getKind()->value : $memory->getKind()->value;
            $line = sprintf('- [%s] (%s) %s', $id, $tag, $text);
            if ($chars + mb_strlen($line) > self::MAX_STATIC_CHARS) {
                break;
            }
            $lines[] = $line;
            $chars += mb_strlen($line);
        }

        $breakdown = [];
        foreach ($counts as $kind => $count) {
            if ($count > 0) {
                $breakdown[] = sprintf('%d %s', $count, $kind);
            }
        }

        $header = sprintf(
            'USER MEMORY INDEX (%d active memories: %s). Relevant details for the '
            . 'current message are provided in turn context; call get_memory if '
            . 'you need other facts.',
            count($sorted),
            implode(', ', $breakdown),
        );

        if ($lines === []) {
            return $header;
        }

        return $header . "\n" . implode("\n", $lines);
    }
}
