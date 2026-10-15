<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use Shared\Domain\ValueObjects\Id;

interface RagMaintenanceCursorRepositoryInterface
{
    public function after(string $queue): ?Id;
    public function advance(string $queue, ?Id $id): void;
}
