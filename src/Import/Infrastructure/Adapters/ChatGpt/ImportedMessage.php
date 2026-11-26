<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use DateTimeImmutable;

/** A message of an exported conversation, cleaned and ready to be recreated. */
final class ImportedMessage
{
    public const USER = 'user';
    public const ASSISTANT = 'assistant';

    /** @param list<ImportedAttachment> $attachments */
    public function __construct(
        public readonly string $role,
        public readonly string $text,
        public readonly DateTimeImmutable $sentAt,
        public readonly array $attachments = [],
    ) {
    }

    /** @return list<ImportedAttachment> */
    public function attachments(string $kind): array
    {
        return array_values(array_filter(
            $this->attachments,
            static fn (ImportedAttachment $attachment): bool => $attachment->kind === $kind,
        ));
    }
}
