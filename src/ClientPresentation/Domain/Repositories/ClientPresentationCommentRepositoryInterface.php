<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Repositories;

use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;

interface ClientPresentationCommentRepositoryInterface extends RepositoryInterface
{
    public function add(ClientPresentationCommentEntity $comment): static;

    public function remove(ClientPresentationCommentEntity $comment): static;

    /**
     * @throws ClientPresentationCommentNotFoundException
     */
    public function ofId(Id $id): ClientPresentationCommentEntity;

    public function filterByPresentation(ClientPresentationEntity $presentation): static;

    public function filterByStatus(string $status): static;

    public function sortByCreated(SortDirection $dir): static;
}
