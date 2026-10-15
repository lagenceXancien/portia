<?php

declare(strict_types=1);

namespace Dataset\Domain\Repositories;

use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\SortParameter;
use Dataset\Domain\ValueObjects\Type;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

interface DataUnitRepositoryInterface extends RepositoryInterface
{
    /**
     * @param AbstractDataUnitEntity $unit
     * @return static
     */
    public function add(AbstractDataUnitEntity $unit): static;

    /**
     * @param AbstractDataUnitEntity $unit
     * @return static
     */
    public function remove(AbstractDataUnitEntity $unit): static;

    /** Whether the source is referenced by an assistant or PromptKit preset. */
    public function isInUse(Id|AbstractDataUnitEntity $unit): bool;

    /**
     * @param Id $id
     * @return AbstractDataUnitEntity
     * @throws DataUnitNotFoundException
     */
    public function ofId(Id $id): AbstractDataUnitEntity;

    /**
     * Filters entities owned by user.
     *
     * @param Id|UserEntity $user
     * @return static
     */
    public function filterByUser(Id|UserEntity $user): static;

    /**
     * Filters entities owned by workspace.
     *
     * @param Id|WorkspaceEntity $workspace
     * @return static
     */
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static;

    /** @param Id|list<Id> $ids */
    public function filterById(Id|array $ids): static;

    public function excludeOwnedBy(Id|UserEntity $user): static;

    /**
     * Filters entities accssible to user within workspace.
     *
     * @param Id|UserEntity $user
     * @param Id|WorkspaceEntity $workspace
     * @return static
     */
    public function filterByAccessScope(
        Scope $scope,
        null|Id|UserEntity $user = null,
        null|Id|WorkspaceEntity $workspace = null
    ): static;

    /**
     * @param Type $type
     * @return static
     */
    public function filterByType(Type $type): static;

    /**
     * @param string $terms
     * @return static
     */
    public function search(string $terms): static;

    /**
     * @param SortDirection $dir
     * @param null|SortParameter $param
     * @return static
     */
    public function sort(
        SortDirection $dir,
        ?SortParameter $param = null
    ): static;

    /**
     * @param AbstractDataUnitEntity $cursor
     * @return Iterator<AbstractDataUnitEntity>
     */
    public function startingAfter(AbstractDataUnitEntity $cursor): Iterator;

    /**
     * @param AbstractDataUnitEntity $cursor
     * @return Iterator<AbstractDataUnitEntity>
     */
    public function endingBefore(AbstractDataUnitEntity $cursor): Iterator;
}
