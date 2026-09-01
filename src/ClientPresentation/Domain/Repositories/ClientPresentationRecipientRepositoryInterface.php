<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Repositories;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface ClientPresentationRecipientRepositoryInterface extends RepositoryInterface
{
    public function add(ClientPresentationRecipientEntity $recipient): static;

    public function remove(ClientPresentationRecipientEntity $recipient): static;

    /**
     * @throws ClientPresentationRecipientNotFoundException
     */
    public function ofId(Id $id): ClientPresentationRecipientEntity;

    /**
     * @throws ClientPresentationRecipientNotFoundException
     */
    public function ofToken(string $token): ClientPresentationRecipientEntity;

    /**
     * @throws ClientPresentationRecipientNotFoundException
     */
    public function ofReviewToken(string $token, string $action): ClientPresentationRecipientEntity;

    public function filterByPresentation(ClientPresentationEntity $presentation): static;
}
