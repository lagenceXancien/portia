<?php

declare(strict_types=1);

namespace Stat\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Stat\Domain\ValueObjects\ProductEventName;

/**
 * A daily counter for one product event. Deliberately holds no user,
 * workspace or session reference: the analytics of B9.1 aggregate journeys,
 * never people. See docs/ANALYTICS_EVENTS.md.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_event')]
#[ORM\Index(columns: ['date', 'name'])]
class ProductEventEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, name: 'date')]
    private DateTimeInterface $date;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: ProductEventName::class)]
    private ProductEventName $name;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $module;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $attribute;

    #[ORM\Column(type: Types::INTEGER)]
    private int $metric;

    public function __construct(
        ProductEventName $name,
        string $module = '',
        string $attribute = '',
        ?DateTimeImmutable $day = null,
        int $count = 1,
    ) {
        $this->identifier = new Id();
        $this->name = $name;
        $this->module = $module;
        $this->attribute = $attribute;
        $this->date = $day ?? new DateTimeImmutable('today');
        $this->metric = max(1, $count);
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getDate(): DateTimeInterface
    {
        return $this->date;
    }

    public function getName(): ProductEventName
    {
        return $this->name;
    }

    public function getModule(): string
    {
        return $this->module;
    }

    public function getAttribute(): string
    {
        return $this->attribute;
    }

    public function getMetric(): int
    {
        return $this->metric;
    }

    public function increment(int $count = 1): void
    {
        $this->metric += max(1, $count);
    }
}
