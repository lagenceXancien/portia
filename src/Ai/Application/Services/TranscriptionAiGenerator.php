<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionAiGenerator
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private ?TranscriptionGenerationPolicy $policy = null,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
    ) {
        $this->policy ??= new TranscriptionGenerationPolicy($this->utilityModel);
    }

    public function generate(
        WorkspaceEntity $workspace,
        string $prompt,
        float $temperature,
        string $emptyResponseMessage,
        ?string $preferredModel = null,
    ): TranscriptionGenerationResult {
        $model = $this->policy->modelFor($workspace, $preferredModel);
        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => $temperature,
        ]);

        $text = '';
        $streamCost = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $text .= $chunk->delta;
                continue;
            }

            if ($chunk instanceof UsagePart) {
                $streamCost = $chunk->cost;
                continue;
            }

            if ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $text .= (string) $chunk->data;
            }
        }

        $cost = $streamCost ?? $generator->getReturn();
        $text = trim($text);
        if ($text === '') {
            throw new ApiException($emptyResponseMessage);
        }

        return new TranscriptionGenerationResult($model, $text, $cost);
    }
}
