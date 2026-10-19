<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Exceptions\WebIngestionJobNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

interface WebIngestionJobRepositoryInterface extends RepositoryInterface
{
    public function add(WebIngestionJobEntity $job): static;

    public function remove(WebIngestionJobEntity $job): static;

    /**
     * @throws WebIngestionJobNotFoundException
     */
    public function ofId(Id $id): WebIngestionJobEntity;

    public function ofCreditReservationId(
        string $reservationId,
    ): ?WebIngestionJobEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;
}
