<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use DateTimeImmutable;

/** An exported conversation, as read from one file of the export. */
final class ImportedConversation
{
    /** @param list<ImportedMessage> $messages */
    public function __construct(
        public readonly string $originalId,
        public readonly string $title,
        public readonly ?string $url,
        public readonly ?DateTimeImmutable $exportedAt,
        public readonly array $messages,
        public readonly int $droppedMessages,
    ) {
    }

    public function firstMessageAt(): DateTimeImmutable
    {
        return $this->messages[0]->sentAt;
    }

    public function lastMessageAt(): DateTimeImmutable
    {
        return $this->messages[count($this->messages) - 1]->sentAt;
    }

    /** @return list<ImportedAttachment> */
    public function attachments(string $kind): array
    {
        $found = [];
        foreach ($this->messages as $message) {
            $found = [...$found, ...$message->attachments($kind)];
        }

        return $found;
    }
}
