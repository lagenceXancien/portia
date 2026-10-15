<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;

/** Execution context supplied by the provider loop, never by model-authored arguments. */
interface MessageContextToolInterface extends ToolInterface
{
    public function isAvailableForModel(MessageEntity $message, Model $model): bool;

    public function callForMessage(
        MessageEntity $message,
        Model $model,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse;
}
