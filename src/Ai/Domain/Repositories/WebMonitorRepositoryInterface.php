<?php

declare(strict_types=1);

namespace Ai\Domain\Repositories;

use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Exceptions\WebMonitorNotFoundException;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

interface WebMonitorRepositoryInterface extends RepositoryInterface
{
    public function add(WebMonitorEntity $monitor): static;

    public function remove(WebMonitorEntity $monitor): static;

    /**
     * @throws WebMonitorNotFoundException
     */
    public function ofId(Id $id): WebMonitorEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    /**
     * @return Iterator<WebMonitorEntity>
     */
    public function dueActive(int $limit = 20): Iterator;
}
