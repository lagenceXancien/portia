<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use DateTimeImmutable;
use User\Domain\Entities\UserEntity;

/**
 * Who last wrote each block of an editor document: a person or the
 * assistant. Worked out on the server at every write, by comparing the
 * blocks before and after it, so no client has to report it.
 *
 * Kept in the document's meta, keyed by block id:
 * `{ kind: "user"|"agent", user_id, name, at }`.
 */
final class EditorBlockAuthors
{
    public const META_KEY = 'editor_block_authors';

    public function __construct(
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
    ) {
    }

    /**
     * @param list<array<string,mixed>> $before the blocks as they were before the write
     */
    public function record(DocumentEntity $document, array $before, UserEntity $user, bool $byAgent = false, ?string $routine = null): void
    {
        $previous = [];
        // Blocks never saved from the editor carry no id yet: they are
        // recognised by their text, each once.
        $anonymous = [];
        foreach ($before as $block) {
            if (!is_array($block)) {
                continue;
            }

            if (is_string($block['id'] ?? null) && $block['id'] !== '') {
                $previous[$block['id']] = $this->text($block);
            } else {
                $text = $this->text($block);
                $anonymous[$text] = ($anonymous[$text] ?? 0) + 1;
            }
        }

        $known = $document->getMeta(self::META_KEY);
        $known = is_array($known) ? $known : [];
        // A Routine writes for the person who signed it (e18): named after the Routine.
        $author = [
            'kind' => $routine !== null ? 'routine' : ($byAgent ? 'agent' : 'user'),
            'user_id' => (string) $user->getId(),
            'name' => $routine !== null ? mb_substr($routine, 0, 120) : ($byAgent ? null : $this->name($user)),
            'at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];
        $authors = [];

        foreach ($document->getEditorValue()['blocks'] ?? [] as $block) {
            $id = is_array($block) ? ($block['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }

            // A block keeps its author until its text changes; a formatting
            // difference between two writers' markup is not a change.
            $text = $this->text($block);
            $unchanged = array_key_exists($id, $previous)
                ? $previous[$id] === $text
                : ($anonymous[$text] ?? 0) > 0 && $anonymous[$text]-- > 0;
            if ($unchanged && isset($known[$id])) {
                $authors[$id] = $known[$id];
            } elseif (!$unchanged) {
                $authors[$id] = $author;
            }
        }

        if ($authors === []) {
            $document->removeMeta(self::META_KEY);
            return;
        }

        $document->addMeta(self::META_KEY, $authors);
    }

    private function text(array $block): string
    {
        return $this->formatter->editorValueToMarkdown(['blocks' => [$block]]);
    }

    private function name(UserEntity $user): string
    {
        $name = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);

        return $name !== '' ? $name : (string) $user->getEmail()?->value;
    }
}
