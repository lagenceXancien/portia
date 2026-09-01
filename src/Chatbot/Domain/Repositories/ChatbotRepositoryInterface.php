<?php

declare(strict_types=1);

namespace Chatbot\Domain\Repositories;

use Chatbot\Domain\Entities\ChatbotEntity;
use Chatbot\Domain\Exceptions\ChatbotNotFoundException;
use Chatbot\Domain\ValueObjects\SortParameter;
use Chatbot\Domain\ValueObjects\Status;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * This interface defines the contract for a bot repository.
 * It extends the RepositoryInterface and provides additional methods specific 
 * to bot entities.
 */
interface ChatbotRepositoryInterface extends RepositoryInterface
{
    /**
     * Add a bot entity to the repository.
     *
     * @param ChatbotEntity $bot The bot entity to add.
     * @return static Returns an instance of the repository with the added 
     * bot entity.
     */
    public function add(ChatbotEntity $bot): static;

    /**
     * Remove a bot entity from the repository.
     *
     * @param ChatbotEntity $bot The bot entity to remove.
     * @return static Returns an instance of the repository without the removed 
     * bot entity.
     */
    public function remove(ChatbotEntity $bot): static;

    /**
     * Retrieve a bot entity by its ID.
     *
     * @param Id $id The ID of the bot entity.
     * @return ChatbotEntity Returns the bot entity.
     * @throws ChatbotNotFoundException If the bot entity is not found.
     */
    public function ofId(Id $id): ChatbotEntity;

    /**
     * Filters entities owned by user.
     * 
     * @param Id|UserEntity $user The user ID or user entity to filter by.
     * @return static Returns an instance of the repository with the filtered 
     * bot entities.
     */
    public function filterByUser(Id|UserEntity $user): static;

    /**
     * Filters entities owned by workspace.
     * 
     * @param Id|WorkspaceEntity $workspace The workspace ID or workspace entity to filter by.
     * @return static Returns an instance of the repository with the filtered 
     * bot entities.
     */
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    /**
     * Filter the bot entities in the repository by status.
     * 
     * @param Status $status The status to filter by.
     * @return static Returns an instance of the repository with the filtered 
     * bot entities.
     */
    public function filterByStatus(Status $status): static;

    /**
     * Filter the bot entities in the repository by search query.
     *
     * @param string $query The search query string.
     * @return static Returns an instance of the repository with the filtered 
     * bot entities matching the search query.
     */
    public function search(string $query): static;

    /**
     * Sort the bot entities in the repository.
     *
     * @param SortDirection $dir The sort direction.
     * @param SortParameter|null $param The sort parameter (optional).
     * @return static Returns an instance of the repository with the sorted 
     * bot entities.
     */
    public function sort(
        SortDirection $dir,
        ?SortParameter $param = null
    ): static;

    /**
     * Retrieve bot entities starting after a given bot entity.
     *
     * @param ChatbotEntity $cursor The bot entity to start after.
     * @return Traversable<ChatbotEntity> Returns a traversable collection of
     * bot entities.
     */
    public function startingAfter(ChatbotEntity $cursor): Traversable;

    /**
     * Retrieve bot entities ending before a given bot entity.
     *
     * @param ChatbotEntity $cursor The bot entity to end before.
     * @return Traversable<ChatbotEntity> Returns a traversable collection of
     * bot entities.
     */
    public function endingBefore(ChatbotEntity $cursor): Traversable;
}
