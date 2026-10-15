<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use JsonSerializable;
use Override;

/**
 * Etat de remplissage de la memoire d'un utilisateur. `percent` est ce qui
 * alimente le « la memoire est remplie a X % » de l'ecran de gestion.
 */
final class MemoryUsage implements JsonSerializable
{
    public function __construct(
        public readonly int $used,
        public readonly int $limit,
    ) {
    }

    public function percent(): float
    {
        if ($this->limit <= 0) {
            return 100.0;
        }

        return round(min(100.0, ($this->used / $this->limit) * 100), 1);
    }

    public function isFull(): bool
    {
        return $this->used >= $this->limit;
    }

    public function remaining(): int
    {
        return max(0, $this->limit - $this->used);
    }

    /**
     * @return array{used:int, limit:int, percent:float, is_full:bool, remaining:int}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'used' => $this->used,
            'limit' => $this->limit,
            'percent' => $this->percent(),
            'is_full' => $this->isFull(),
            'remaining' => $this->remaining(),
        ];
    }
}
