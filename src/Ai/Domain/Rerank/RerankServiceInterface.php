<?php

declare(strict_types=1);

namespace Ai\Domain\Rerank;

use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;

interface RerankServiceInterface extends AiServiceInterface
{
    /**
     * @param array<int,string> $documents
     * @return array{
     *     results:array<int,array{index:int,score:float,text:string}>,
     *     cost:\Billing\Domain\ValueObjects\CreditCount,
     *     model:string|null,
     *     provider:string|null,
     *     usage:array<string,mixed>
     * }
     */
    public function rerank(
        Model $model,
        string $query,
        array $documents,
        int $topN = 5
    ): array;
}
