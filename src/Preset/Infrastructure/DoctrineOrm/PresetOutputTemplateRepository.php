<?php

declare(strict_types=1);

namespace Preset\Infrastructure\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PresetOutputTemplateRepository extends AbstractRepository implements PresetOutputTemplateRepositoryInterface
{
    private const ENTITY_CLASS = PresetOutputTemplateEntity::class;
    private const ALIAS = 'presetOutputTemplate';

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PresetOutputTemplateEntity $template): static
    {
        $this->em->persist($template);

        return $this;
    }

    public function remove(PresetOutputTemplateEntity $template): static
    {
        $this->em->remove($template);

        return $this;
    }

    public function ofId(Id $id): PresetOutputTemplateEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof PresetOutputTemplateEntity) {
            return $object;
        }

        throw new PresetOutputTemplateNotFoundException($id);
    }

    public function filterByPreset(Id|PresetEntity $preset): static
    {
        $id = $preset instanceof PresetEntity ? $preset->getId() : $preset;

        return $this->filter(static function ($qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.preset = :presetId')
                ->setParameter(':presetId', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    public function filterDefault(bool $isDefault = true): static
    {
        return $this->filter(static function ($qb) use ($isDefault) {
            $qb->andWhere(self::ALIAS . '.isDefault = :isDefault')
                ->setParameter(':isDefault', $isDefault, Types::BOOLEAN);
        });
    }
}
