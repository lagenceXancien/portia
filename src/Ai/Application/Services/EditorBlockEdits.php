<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use InvalidArgumentException;

/**
 * Applies an assistant's edits to an editor document, block by block.
 *
 * A block is addressed by its id, or by `pos-N` while the document has never
 * been saved from the editor and its blocks carry no id yet. Every block
 * leaves with an id, so the next read can address it.
 */
final class EditorBlockEdits
{
    public const MAX_OPERATIONS = 50;

    private const ACTIONS = ['replace', 'insert_after', 'insert_before', 'delete'];

    public function __construct(
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
    ) {
    }

    /** The address an assistant uses for the block at `$index`. */
    public static function ref(array $block, int $index): string
    {
        $id = $block['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : 'pos-' . $index;
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param list<mixed> $operations
     * @param null|callable(string):?array $media a media block's data for a Library item id, null when it may not be shown
     * @return array{blocks:list<array<string,mixed>>,changed:list<string>,removed:list<string>}
     * @throws InvalidArgumentException with a message the assistant can act on
     */
    public function apply(array $blocks, array $operations, ?callable $media = null): array
    {
        if ($operations === []) {
            throw new InvalidArgumentException('Give at least one operation.');
        }

        if (count($operations) > self::MAX_OPERATIONS) {
            throw new InvalidArgumentException(
                'Too many operations at once (' . self::MAX_OPERATIONS . ' at most); replace a larger stretch instead.'
            );
        }

        // Addresses are read on the document as it was, before any edit.
        $refs = [];
        foreach (array_values($blocks) as $index => $block) {
            $refs[] = self::ref($block, $index);
        }
        $blocks = array_values($blocks);
        $changed = [];
        $removed = [];

        foreach ($operations as $number => $operation) {
            $label = 'Operation ' . ($number + 1);
            $action = is_array($operation) ? (string) ($operation['action'] ?? '') : '';
            $target = is_array($operation) ? trim((string) ($operation['block_id'] ?? '')) : '';

            if (!in_array($action, self::ACTIONS, true)) {
                throw new InvalidArgumentException("$label: action must be one of " . implode(', ', self::ACTIONS) . '.');
            }

            $edge = $target === 'start' || $target === 'end' || $target === '';
            $position = $edge ? null : array_search($target, $refs, true);

            if ($position === false || ($edge && !str_starts_with($action, 'insert'))) {
                throw new InvalidArgumentException(
                    "$label: no block \"$target\" in the document. Read the document again for its current block ids."
                );
            }

            // The page's tooling stays: an action (e14) or the instructions (e13) is written after, not over.
            if ($action === 'replace' && in_array($blocks[$position]['type'] ?? '', ['action', 'instructions'], true)) {
                throw new InvalidArgumentException(
                    "$label: \"$target\" is " . (($blocks[$position]['type'] ?? '') === 'action' ? 'an action of the page' : "the page's instructions")
                    . '; insert_after it instead of replacing it.'
                );
            }

            if ($action === 'delete') {
                $removed[] = $refs[$position];
                array_splice($blocks, $position, 1);
                array_splice($refs, $position, 1);
                continue;
            }

            $new = $this->blocksFor($operation, $label, $media);

            if ($action === 'replace') {
                // The first block keeps the address, so what was anchored to
                // it (comments, a reader's place) stays with it.
                $new[0]['id'] = $refs[$position];
                array_splice($blocks, $position, 1, $new);
                array_splice($refs, $position, 1, array_column($new, 'id'));
            } else {
                $at = match (true) {
                    $target === 'start' => 0,
                    $target === 'end' || $target === '' => count($blocks),
                    $action === 'insert_before' => $position,
                    default => $position + 1,
                };
                array_splice($blocks, $at, 0, $new);
                array_splice($refs, $at, 0, array_column($new, 'id'));
            }

            array_push($changed, ...array_column($new, 'id'));
        }

        // Every block leaves with a real id.
        $final = [];
        foreach ($blocks as $index => $block) {
            $final[$refs[$index]] = str_starts_with($refs[$index], 'pos-') ? $this->newId() : $refs[$index];
            $blocks[$index]['id'] = $final[$refs[$index]];
        }

        return [
            'blocks' => $blocks,
            // A block written then deleted in the same call is not "changed".
            'changed' => array_values(array_unique(array_map(
                fn (string $ref): string => $final[$ref],
                array_filter($changed, fn (string $ref): bool => isset($final[$ref]))
            ))),
            'removed' => array_values(array_unique($removed)),
        ];
    }

    /**
     * The blocks an operation writes: its Markdown, then the media it places
     * (e12), a Library item the page shows with its card.
     *
     * @return non-empty-list<array<string,mixed>>
     */
    private function blocksFor(array $operation, string $label, ?callable $media): array
    {
        $itemId = trim((string) ($operation['media'] ?? ''));
        $markdown = (string) ($operation['markdown'] ?? '');
        $blocks = $itemId !== '' && trim($markdown) === '' ? [] : $this->blocksFrom($markdown, $label);

        if ($itemId !== '') {
            $data = $media !== null ? $media($itemId) : null;
            if (!is_array($data)) {
                throw new InvalidArgumentException(
                    "$label: no media \"$itemId\" this person may show. Use the id a media tool returned."
                );
            }

            $blocks[] = ['id' => $this->newId(), 'type' => 'avataworkAsset', 'data' => $data];
        }

        return $blocks;
    }

    /** @return non-empty-list<array<string,mixed>> */
    private function blocksFrom(string $markdown, string $label): array
    {
        $blocks = $this->formatter->markdownToEditorValue($markdown)['blocks'] ?? [];

        if ($blocks === []) {
            throw new InvalidArgumentException("$label: markdown is empty; use \"delete\" to remove a block.");
        }

        return array_map(fn (array $block): array => ['id' => $this->newId()] + $block, array_values($blocks));
    }

    private function newId(): string
    {
        return bin2hex(random_bytes(5));
    }
}
