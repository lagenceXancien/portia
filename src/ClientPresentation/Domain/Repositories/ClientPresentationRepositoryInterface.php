<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Repositories;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ClientPresentationRepositoryInterface extends RepositoryInterface
{
    public function add(ClientPresentationEntity $presentation): static;

    public function remove(ClientPresentationEntity $presentation): static;

    /**
     * @throws ClientPresentationNotFoundException
     */
    public function ofId(Id $id): ClientPresentationEntity;

    /**
     * @throws ClientPresentationNotFoundException
     */
    public function ofPublicToken(string $token): ClientPresentationEntity;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByUser(UserEntity $user): static;

    public function filterByFolder(WorkFolderEntity $folder): static;

    public function filterByStatus(string $status): static;

    public function sortByUpdated(SortDirection $dir): static;

    public function sortByCreated(SortDirection $dir): static;
}
