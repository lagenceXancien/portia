<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use DomainException;

final readonly class RagAssistantReference
{
    public function __construct(
        public string $provider,
        public string $remoteId,
        public string $dataHost,
        public string $region,
        public string $status,
    ) {
        if ($provider === '' || $remoteId === '' || $dataHost === '' || $region === '') {
            throw new DomainException('Managed RAG assistant reference is incomplete.');
        }
    }
}
