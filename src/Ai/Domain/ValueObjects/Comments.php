<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * Notes the user left on passages of a Canvas document, sent together with one
 * message.
 *
 * A sibling of Quote rather than a replacement for it: Quote is a single
 * snippet from the conversation and stays as it is, while a round of Canvas
 * comments is a list, which a TEXT column cannot hold.
 *
 * Each entry is {text, comment, artifact_id, artifact_title}: the passage, the
 * note on it, and which document it came from.
 */
#[ORM\Embeddable]
class Comments implements JsonSerializable
{
    #[ORM\Column(type: Types::JSON, name: 'comments', nullable: true)]
    public readonly ?array $data;

    public function __construct(?array $data = null)
    {
        $entries = array_values(array_filter(array_map(
            static function ($entry): ?array {
                if (!is_array($entry)) {
                    return null;
                }

                $text = trim((string) ($entry['text'] ?? ''));
                $comment = trim((string) ($entry['comment'] ?? ''));

                if ($text === '' && $comment === '') {
                    return null;
                }

                return [
                    'text' => $text,
                    'comment' => $comment,
                    'artifact_id' => (string) ($entry['artifact_id'] ?? ''),
                    'artifact_title' => (string) ($entry['artifact_title'] ?? ''),
                ];
            },
            $data ?? []
        )));

        $this->data = $entries ?: null;
    }

    public function isEmpty(): bool
    {
        return !$this->data;
    }

    /**
     * The comments as the model should read them: each passage followed by the
     * note on it, so it knows which part of the document to change.
     */
    public function toPrompt(): string
    {
        if (!$this->data) {
            return '';
        }

        $lines = [];

        foreach ($this->data as $entry) {
            $title = $entry['artifact_title'] !== ''
                ? $entry['artifact_title']
                : 'the document';

            $lines[] = sprintf(
                "On this passage of \"%s\":\n> %s\nThe user commented: %s",
                $title,
                $entry['text'],
                $entry['comment']
            );
        }

        return implode("\n\n", $lines);
    }

    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->data;
    }
}
