<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\ValueObjects\CreditCount;

final class WatchAiCompletionGateway
{
    public function __construct(private AiServiceFactoryInterface $factory)
    {
    }

    /** @param array<string,mixed> $options */
    public function generate(
        Model $model,
        array $options,
        string $unsupportedMessage,
    ): WatchAiCompletionResult {
        $service = $this->factory->create(
            CompletionServiceInterface::class,
            $model,
        );
        if (!$service instanceof CompletionServiceInterface) {
            throw new ApiException($unsupportedMessage);
        }
        $generator = $service->generateCompletion($model, $options);
        $content = '';
        $cost = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $content .= $chunk->delta;
                continue;
            }
            if ($chunk instanceof UsagePart) {
                $cost = $chunk->cost;
                continue;
            }
            if ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $content .= (string) $chunk->data;
            }
        }
        $cost ??= $generator->getReturn();

        return new WatchAiCompletionResult(
            $content,
            $this->credits($cost),
        );
    }

    private function credits(mixed $cost): float
    {
        return $cost instanceof CreditCount ? (float) $cost->value : 0.0;
    }
}
