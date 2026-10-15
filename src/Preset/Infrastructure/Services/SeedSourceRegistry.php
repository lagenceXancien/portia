<?php

declare(strict_types=1);

namespace Preset\Infrastructure\Services;

use InvalidArgumentException;

/**
 * Where plugins add their own Starter content sets, from their boot().
 */
final class SeedSourceRegistry
{
    /** @var array<string,SeedSourceInterface> */
    private array $sources = [];

    public function add(SeedSourceInterface $source): self
    {
        if (isset($this->sources[$source->key()])) {
            throw new InvalidArgumentException(
                'A seed set is already registered as ' . $source->key()
            );
        }

        $this->sources[$source->key()] = $source;
        return $this;
    }

    public function get(string $key): ?SeedSourceInterface
    {
        return $this->sources[$key] ?? null;
    }

    /** @return array<string,SeedSourceInterface> */
    public function all(): array
    {
        return $this->sources;
    }
}
