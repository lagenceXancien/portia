<?php

declare(strict_types=1);

namespace Ai\Domain\Completion;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Generator;

interface MessageServiceInterface extends AiServiceInterface
{
    /**
     * @return Generator<int,StreamPartInterface>
     * @throws ApiException
     * @throws DomainException
     */
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator;
}
