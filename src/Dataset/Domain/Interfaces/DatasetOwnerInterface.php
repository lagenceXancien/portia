<?php

declare(strict_types=1);

namespace Dataset\Domain\Interfaces;

use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Shared\Domain\ValueObjects\Id;
use Traversable;

interface DatasetOwnerInterface
{
    public function addDataUnit(AbstractDataUnitEntity $unit): void;

    public function removeDataUnit(Id|AbstractDataUnitEntity $unit): ?AbstractDataUnitEntity;

    /**
     * @return Traversable<AbstractDataUnitEntity>
     */
    public function getDataset(): Traversable;
}
