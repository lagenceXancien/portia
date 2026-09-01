<?php

declare(strict_types=1);

namespace Chatbot\Domain\Repositories;

use Chatbot\Domain\Entities\ChatbotEntity;
use Chatbot\Domain\Entities\ContactEntity;
use Chatbot\Domain\Entities\ConversationEntity;
use Chatbot\Domain\Exceptions\ConversationNotFoundException;
use Chatbot\Domain\ValueObjects\SortParameter;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ConversationRepositoryInterface extends RepositoryInterface
{
    public function add(ConversationEntity $conversation): static;
    public function remove(ConversationEntity $conversation): static;

    /**
     * @throws ConversationNotFoundException
     */
    public function ofId(Id $id): ConversationEntity;
    public function filterByContact(Id|ContactEntity $contact): static;
    public function filterByChatbot(Id|ChatbotEntity $chatbot): static;
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;
    public function search(string $query): static;
    public function sort(SortDirection $direction, ?SortParameter $parameter = null): static;

    /**
     * @return Iterator<ConversationEntity>
     */
    public function startingAfter(ConversationEntity $cursor): Iterator;

    /**
     * @return Iterator<ConversationEntity>
     */
    public function endingBefore(ConversationEntity $cursor): Iterator;
}
