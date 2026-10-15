<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use DomainException;

final readonly class RagRetrievalScope
{
    /**
     * @param list<string> $tenantRefs
     * @param list<string> $bindingRefs
     * @param list<string> $documentRefs
     */
    public function __construct(
        public string $workspaceRef,
        public array $tenantRefs,
        public array $bindingRefs,
        public array $documentRefs,
        public int $aclVersion,
    ) {
        if (
            $workspaceRef === ''
            || $documentRefs === []
            || $aclVersion < 1
            || in_array('', $documentRefs, true)
        ) {
            throw new DomainException('Managed RAG retrieval scope is incomplete.');
        }
    }
}
