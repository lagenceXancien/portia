<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use DateTimeImmutable;
use Rag\Domain\Entities\RagUsageMetricEntity;
use Shared\Domain\ValueObjects\Id;

interface RagUsageMetricRepositoryInterface
{
    public function add(RagUsageMetricEntity $metric): void;
    public function sumForWorkspace(Id $workspaceId, DateTimeImmutable $since, string $unit): int;
    public function sumAllSince(DateTimeImmutable $since, string $unit): int;
}
