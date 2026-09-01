<?php

declare(strict_types=1);

namespace Chatbot\Domain\Repositories;

use Chatbot\Domain\Entities\ChatbotEntity;
use Chatbot\Domain\Entities\ContactEntity;
use Chatbot\Domain\Exceptions\ContactNotFoundException;
use Chatbot\Domain\ValueObjects\Email;
use Chatbot\Domain\ValueObjects\ExternalId;
use Chatbot\Domain\ValueObjects\SortParameter;
use Chatbot\Domain\ValueObjects\Status;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\CountryCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ContactRepositoryInterface extends RepositoryInterface
{
    public function add(ContactEntity $contact): static;
    public function remove(ContactEntity $contact): static;

    /**
     * @throws ContactNotFoundException
     */
    public function ofId(Id $id): ContactEntity;

    /**
     * @throws ContactNotFoundException
     */
    public function ofEmail(Email $email): ContactEntity;

    /**
     * @throws ContactNotFoundException
     */
    public function ofExternalId(ExternalId $externalId): ContactEntity;

    public function filterByChatbot(Id|ChatbotEntity $bot): static;
    public function filterByUser(Id|UserEntity $user): static;
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    public function filterByStatus(Status $status): static;
    public function filterByCountryCode(CountryCode $countryCode): static;
    public function search(string $query): static;
    public function sort(
        SortDirection $dir,
        ?SortParameter $param = null
    ): static;

    public function startingAfter(ContactEntity $cursor): Traversable;
    public function endingBefore(ContactEntity $cursor): Traversable;
}
