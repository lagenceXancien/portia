<?php

declare(strict_types=1);

namespace Ai\Domain\Completion;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;

interface CodeCompletionServiceInterface extends AiServiceInterface
{
    /**
     * @return Generator<int,TextDeltaPart,null,CreditCount>
     * @throws ApiException
     * @throws DomainException
     */
    public function generateCodeCompletion(
        Model $model,
        string $prompt,
        string $language,
        array $params = [],
    ): Generator;
}
