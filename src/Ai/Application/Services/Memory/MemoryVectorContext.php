<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Perimetre de recherche vectorielle des souvenirs d'un utilisateur.
 *
 * Calque de WorkFolderContextBlockVectorContext.
 *
 * Attention : FileVectorStore ignore getSearchNamespace() et n'itere que
 * getDatasetIds(). Cette liste d'identifiants est donc la SEULE isolation
 * entre deux utilisateurs — une frontiere de securite, pas un reglage de
 * performance. Elle ne doit jamais etre construite depuis des identifiants
 * venus de l'exterieur.
 */
final class MemoryVectorContext implements VectorSearchContextInterface
{
    /**
     * @param iterable<Id> $ids
     */
    public function __construct(
        private UserEntity $user,
        private iterable $ids,
    ) {
    }

    public function getSearchNamespace(): string
    {
        return 'user_memory_' . (string) $this->user->getId();
    }

    public function getDatasetIds(): iterable
    {
        yield from $this->ids;
    }
}
