<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use DomainException;

final readonly class RagFileUpsert
{
    /** @param array<string,bool|float|int|string|list<string>> $metadata */
    public function __construct(
        public string $providerFileId,
        public string $privatePath,
        public string $safeFilename,
        public array $metadata,
        public string $idempotencyKey,
    ) {
        if (
            $providerFileId === ''
            || $privatePath === ''
            || $safeFilename === ''
            || $idempotencyKey === ''
        ) {
            throw new DomainException('Managed RAG file upsert is incomplete.');
        }
    }
}
