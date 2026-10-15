<?php

declare(strict_types=1);

namespace Assistant\Domain\ValueObjects;

final readonly class AllowedTools
{
    /** @var null|list<string> */
    private ?array $values;

    /** @param null|array<int,mixed> $values */
    public function __construct(?array $values)
    {
        if ($values === null) {
            $this->values = null;
            return;
        }

        $normalized = [];
        foreach ($values as $tool) {
            if (!is_string($tool)) {
                continue;
            }

            $tool = trim($tool);
            if ($tool !== '') {
                $normalized[$tool] = $tool;
            }
        }

        $this->values = array_values($normalized);
    }

    /** @return null|list<string> */
    public function values(): ?array
    {
        return $this->values;
    }
}
