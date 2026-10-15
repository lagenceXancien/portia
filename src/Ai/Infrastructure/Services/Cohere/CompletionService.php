<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Cohere;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Completion\TextCompletionResponse;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;

class CompletionService extends AbstractBaseService implements
    CompletionServiceInterface,
    TextCompletionServiceInterface
{
    private array $aliases = [
        'command-r' => 'command-r-08-2024',
        'command-r-plus' => 'command-r-plus-08-2024'
    ];

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private ModelRegistry $registry,
    ) {
        parent::__construct($registry, 'cohere', 'llm');
    }

    #[Override]
    public function generateCompletion(Model $model, array $params = []): Generator
    {
        $prompt = $params['prompt'] ?? '';

        $body = [
            'model' => $this->aliases[$model->value] ?? $model->value,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ]
            ],
            'stream' => true,
        ];

        if (isset($params['temperature'])) {
            $body['temperature'] = (float)$params['temperature'] / 2;
        }

        if (isset($params['max_tokens'])) {
            $body['max_tokens'] = max(1, (int) $params['max_tokens']);
        }

        $resp = $this->client->sendRequest('POST', '/chat', $body);
        $stream = new StreamResponse($resp);

        $inputTokensCount = 0;
        $outputTokensCount = 0;

        foreach ($stream as $data) {
            $type = $data->type ?? null;

            if ($type == 'content-start' || $type == 'content-delta') {
                yield new TextDeltaPart($data->delta->message->content->text);
                continue;
            }

            if ($type == 'message-end') {
                $inputTokensCount += $data->delta->usage->billed_units->input_tokens ?? 0;
                $outputTokensCount += $data->delta->usage->billed_units->output_tokens ?? 0;
                continue;
            }
        }

        $inputCost = $this->calc->calculate(
            $inputTokensCount,
            $model,
            CostCalculator::INPUT
        );

        $outputCost = $this->calc->calculate(
            $outputTokensCount,
            $model,
            CostCalculator::OUTPUT
        );

        return new CreditCount($inputCost->value + $outputCost->value);
    }

    #[Override]
    public function complete(
        Model $model,
        string $instructions,
        string $input,
        int $maxTokens = 512,
    ): TextCompletionResponse {
        $body = [
            'model' => $this->aliases[$model->value] ?? $model->value,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $instructions,
                ],
                [
                    'role' => 'user',
                    'content' => $input,
                ]
            ],
            'max_tokens' => $maxTokens
        ];

        $resp = $this->client->sendRequest('POST', '/chat', $body);
        $data = json_decode($resp->getBody()->getContents());

        $inputCost = $this->calc->calculate(
            $data->usage->billed_units->input_tokens ?? 0,
            $model,
            CostCalculator::INPUT
        );

        $outputCost = $this->calc->calculate(
            $data->usage->billed_units->output_tokens ?? 0,
            $model,
            CostCalculator::OUTPUT
        );

        $cost = new CreditCount($inputCost->value + $outputCost->value);
        $text = $data->message->content[0]->text ?? '';

        return new TextCompletionResponse(trim((string) $text), $cost);
    }
}
