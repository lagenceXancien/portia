<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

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
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;

class CompletionService extends AbstractBaseService implements
    CompletionServiceInterface,
    TextCompletionServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private ModelRegistry $registry,
    ) {
        parent::__construct($registry, 'openai', 'llm');
    }

    /**
     * @throws RuntimeException
     */
    #[Override]
    public function generateCompletion(Model $model, array $params = []): Generator
    {
        $prompt = $params['prompt'] ?? '';

        $body = [
            'model' => $model->value,
            'input' => [
                [
                    'type' => 'message',
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $prompt
                        ]
                    ]
                ],
            ],
            'temperature' => (int)($params['temperature'] ?? 1),
            'stream' => true
        ];

        if (isset($params['max_tokens'])) {
            $body['max_output_tokens'] = max(1, (int) $params['max_tokens']);
        }

        $resp = $this->client->sendRequest('POST', '/v1/responses', $body);

        $inputTokensCount = 0;
        $outputTokensCount = 0;

        $stream = new StreamResponse($resp);
        foreach ($stream as $data) {
            $type = $data->type ?? null;

            if ($type == 'response.completed') {
                $inputTokensCount += $data->response->usage->input_tokens ?? 0;
                $outputTokensCount += $data->response->usage->output_tokens ?? 0;
                continue;
            }

            if ($type == 'response.output_text.delta') {
                yield new TextDeltaPart($data->delta ?? '');
                continue;
            }
        }

        if ($this->client->hasCustomKey()) {
            // Cost is not calculated for custom keys,
            $cost = new CreditCount(0);
        } else {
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

            $cost = new CreditCount($inputCost->value + $outputCost->value);
        }

        return $cost;
    }

    /**
     * The Responses API is left unbounded on purpose: $maxTokens would map to
     * max_output_tokens, which on reasoning models is spent on reasoning
     * before any visible text, so a small bound can return nothing at all.
     */
    #[Override]
    public function complete(
        Model $model,
        string $instructions,
        string $input,
        int $maxTokens = 512,
    ): TextCompletionResponse {
        $resp = $this->client->sendRequest('POST', '/v1/responses', [
            'model' => $model->value,
            'instructions' => $instructions,
            'input' => [
                [
                    'type' => 'message',
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $input,
                        ]
                    ]
                ]
            ]
        ]);

        $data = json_decode($resp->getBody()->getContents());

        if ($this->client->hasCustomKey()) {
            // Cost is not calculated for custom keys
            $cost = new CreditCount(0);
        } else {
            $inputCost = $this->calc->calculate(
                $data->usage->input_tokens ?? 0,
                $model,
                CostCalculator::INPUT
            );

            $outputCost = $this->calc->calculate(
                $data->usage->output_tokens ?? 0,
                $model,
                CostCalculator::OUTPUT
            );

            $cost = new CreditCount($inputCost->value + $outputCost->value);
        }

        $text = '';
        foreach ($data->output ?? [] as $item) {
            if ($item->type == 'message' && $item->role == 'assistant') {
                $text = $item->content[0]->text;
                break;
            }
        }

        return new TextCompletionResponse(trim((string) $text), $cost);
    }
}
