<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;

/**
 * The media a conversation already holds, addressed by a short reference the
 * model can name.
 *
 * Two call sites need to agree on those references and cannot talk to each
 * other: getSystemInstructions() is handed the MessageEntity and writes the
 * catalogue, while call() is handed only the ConversationEntity and has to
 * resolve what the model wrote back. So the reference is derived from the file
 * itself -- `img_` plus a digest of its id, see {@see RefToken} -- rather than
 * from its position in a list. A positional alias would have to be recomputed
 * identically in both places and would shift the moment a generation landed
 * mid-turn.
 *
 * This exists at all because the model cannot see its own past work: the
 * providers' history builders replay the images a *user* attached and nothing
 * else, so an image the assistant generated three turns ago is invisible
 * unless it is named here.
 */
final class ConversationMediaCatalogue
{
    public const IMAGE_PREFIX = 'img_';

    public const AUDIO_PREFIX = 'aud_';

    /**
     * What counts as something to transcribe: exactly what the transcription
     * provider accepts, no wider. Offering the model a file it will be handed
     * and then refused only spends a turn discovering that.
     *
     * Matched by extension rather than by mime, because attachments arrive
     * with whatever type the browser guessed and many arrive as
     * application/octet-stream. The chat's upload policy accepts these and
     * no other recording (UploadPolicy).
     */
    public const AUDIBLE = [
        'mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'wav', 'webm',
    ];

    /**
     * Every image reachable from a message, oldest first.
     *
     * Walks the branch rather than the whole conversation: a conversation is a
     * tree, and the sibling of an edited message is not part of the history
     * the model is answering from. Same idiom as ToolCollection::hasFiles()
     * and the providers' history builders.
     *
     * @return array<string,MediaReference>
     */
    public function images(
        ConversationEntity $conversation,
        ?MessageEntity $from = null,
    ): array {
        $refs = [];

        foreach ($this->branch($conversation, $from) as $message) {
            // What the user attached...
            foreach ($message->getImages() as $file) {
                $this->collect($refs, $file, $file, true, null);
            }

            // ...and what was generated in reply to it.
            foreach ($message->getLibraryItems() as $item) {
                if (!$item instanceof ImageEntity) {
                    continue;
                }

                $output = $item->getOutputFile();

                if (!$output) {
                    // Still generating, or it failed. Nothing to reference.
                    continue;
                }

                $this->collect(
                    $refs,
                    $output,
                    $output,
                    false,
                    $this->describe($item)
                );
            }
        }

        return $refs;
    }

    /**
     * Every audio or video file attached on this branch, oldest first.
     *
     * Only user attachments: nothing the assistant generates is transcribable
     * except speech it just wrote the words for, which is not worth
     * transcribing back.
     *
     * @return array<string,MediaReference>
     */
    public function audible(
        ConversationEntity $conversation,
        ?MessageEntity $from = null,
    ): array {
        $refs = [];

        foreach ($this->branch($conversation, $from) as $message) {
            foreach ($message->getFiles() as $file) {
                if ($file instanceof ImageFileEntity) {
                    continue;
                }

                if (!in_array($file->getExtension(), self::AUDIBLE, true)) {
                    continue;
                }

                $id = $file->getId()->getValue()->toString();

                if (isset($refs[$id])) {
                    continue;
                }

                $refs[$id] = new MediaReference(
                    id: $id,
                    ref: self::ref($file, self::AUDIO_PREFIX),
                    file: $file,
                    fromUser: true,
                    description: null,
                    name: is_string($file->getMeta('name'))
                        ? $file->getMeta('name')
                        : null,
                );
            }
        }

        return $refs;
    }

    /**
     * The audio catalogue as the model reads it, or null when the
     * conversation holds nothing to transcribe.
     */
    public function renderAudible(
        ConversationEntity $conversation,
        ?MessageEntity $from = null,
    ): ?string {
        $refs = $this->audible($conversation, $from);

        if ($refs === []) {
            return null;
        }

        $lines = [];

        foreach ($refs as $ref) {
            $lines[] = '- ' . $ref->ref . ' — '
                . ($ref->name ?? 'an attached recording');
        }

        return "AUDIO AND VIDEO ATTACHED TO THIS CONVERSATION\n"
            . implode("\n", $lines);
    }

    /**
     * Resolve what the model wrote back to a stored file.
     *
     * Tolerant on purpose: models drop the prefix, paste a full id, or change
     * the case. None of those is worth failing a generation over.
     */
    public function resolve(
        ConversationEntity $conversation,
        string $ref,
        ?MessageEntity $from = null,
    ): ?AbstractFileEntity {
        $needle = strtolower(trim($ref));

        foreach ([self::IMAGE_PREFIX, self::AUDIO_PREFIX] as $prefix) {
            if (str_starts_with($needle, $prefix)) {
                $needle = substr($needle, strlen($prefix));
                break;
            }
        }

        if ($needle === '') {
            return null;
        }

        // Both spaces, because the prefix is a hint rather than a namespace:
        // the id behind it is unique either way, and a model that writes the
        // wrong prefix for the right file should still be understood.
        $candidates = $this->images($conversation, $from)
            + $this->audible($conversation, $from);

        foreach ($candidates as $candidate) {
            if (RefToken::matches($candidate->id, $needle)) {
                return $candidate->file;
            }
        }

        // Conversations that predate the digest carry references cut from the
        // head of an id. They were ambiguous the day they were written -- the
        // files of one turn share that head -- but a stale reference resolving
        // to a sibling still beats it resolving to nothing at all.
        foreach ($candidates as $candidate) {
            if (str_starts_with(strtolower($candidate->id), $needle)) {
                return $candidate->file;
            }
        }

        return null;
    }

    /**
     * The catalogue as the model reads it, or null when there is nothing to
     * say -- an empty heading is worse than no heading, and this text rides on
     * every request for the life of the conversation.
     */
    public function render(
        ConversationEntity $conversation,
        ?MessageEntity $from = null,
    ): ?string {
        $refs = $this->images($conversation, $from);

        if ($refs === []) {
            return null;
        }

        $lines = [];

        foreach ($refs as $ref) {
            $lines[] = '- ' . $ref->ref . ' — ' . $ref->label();
        }

        return "IMAGES ALREADY IN THIS CONVERSATION\n"
            . implode("\n", $lines);
    }

    public static function ref(
        AbstractFileEntity $file,
        string $prefix = self::IMAGE_PREFIX,
    ): string {
        return $prefix . RefToken::of($file->getId()->getValue()->toString());
    }

    /**
     * @param array<string,MediaReference> $refs
     */
    private function collect(
        array &$refs,
        AbstractFileEntity $file,
        ImageFileEntity $image,
        bool $fromUser,
        ?string $description,
    ): void {
        $id = $file->getId()->getValue()->toString();

        // The same image referenced twice -- attached once and then used as a
        // reference later -- is one entry, not two.
        if (isset($refs[$id])) {
            return;
        }

        $refs[$id] = new MediaReference(
            id: $id,
            ref: self::ref($file),
            file: $file,
            fromUser: $fromUser,
            description: $description,
            width: $image->getWidth()->value,
            height: $image->getHeight()->value,
            name: is_string($file->getMeta('name'))
                ? $file->getMeta('name')
                : null,
        );
    }

    /** What the image was asked for, for the model to recognise it by. */
    private function describe(ImageEntity $item): ?string
    {
        $title = $item->getTitle()->value;

        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        $prompt = $item->getRequestParams()->prompt ?? null;

        return is_string($prompt) && trim($prompt) !== ''
            ? trim($prompt)
            : null;
    }

    /**
     * @return iterable<MessageEntity>
     */
    private function branch(
        ConversationEntity $conversation,
        ?MessageEntity $from,
    ): iterable {
        $anchor = $from ?? $conversation->getLastMessage();

        if (!$anchor) {
            return [];
        }

        $chain = [];
        $current = $anchor;

        while ($current) {
            $chain[] = $current;
            $current = $current->getParent();
        }

        // Collected leaf-first; the model reads it oldest-first.
        return array_reverse($chain);
    }
}
