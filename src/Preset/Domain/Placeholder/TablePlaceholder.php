<?php

declare(strict_types=1);

namespace Preset\Domain\Placeholder;

use Override;

class TablePlaceholder extends AbstractPlaceholder implements PlaceholderInterface
{
    /**
     * @var array<int,array{name:string,label:string}>
     */
    public array $columns = [];

    public function __construct(string $name)
    {
        parent::__construct($name, Type::TABLE);
    }

    public function addColumn(string $name, ?string $label = null): self
    {
        $name = trim($name);
        if ($name === '') {
            return $this;
        }

        $this->columns[] = [
            'name' => $name,
            'label' => trim((string) $label) !== ''
                ? trim((string) $label)
                : ucfirst(str_replace('_', ' ', $name)),
        ];

        return $this;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return array_merge(
            $this->toArray(),
            [
                'columns' => $this->columns,
            ]
        );
    }
}
