<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ArtifactNotFoundException;

/**
 * Lookups the Canvas tools need. Listing and filtering artifacts for the
 * Library goes through LibraryItemRepositoryInterface like every other item
 * type; this interface only covers addressing an artifact by the identifier
 * the model chose for it.
 */
interface ArtifactRepositoryInterface
{
    public function add(ArtifactEntity $artifact): self;

    public function remove(ArtifactEntity $artifact): self;

    /**
     * @throws ArtifactNotFoundException
     */
    public function ofIdentifier(
        ConversationEntity $conversation,
        string $identifier
    ): ArtifactEntity;

    /**
     * Whether the conversation already holds an artifact under this
     * identifier.
     */
    public function hasIdentifier(
        ConversationEntity $conversation,
        string $identifier
    ): bool;
}
