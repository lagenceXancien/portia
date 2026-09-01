<?php

declare(strict_types=1);

namespace Preset\Domain\Repositories;

use Iterator;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PresetOutputTemplateRepositoryInterface extends RepositoryInterface
{
    public function add(PresetOutputTemplateEntity $template): static;

    public function remove(PresetOutputTemplateEntity $template): static;

    /**
     * @throws PresetOutputTemplateNotFoundException
     */
    public function ofId(Id $id): PresetOutputTemplateEntity;

    public function filterByPreset(Id|PresetEntity $preset): static;

    public function filterDefault(bool $isDefault = true): static;

    /**
     * @return Iterator<PresetOutputTemplateEntity>
     */
    public function getIterator(): Iterator;
}
