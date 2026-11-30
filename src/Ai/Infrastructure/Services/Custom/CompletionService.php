<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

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
        private Helper $helper,
        private ModelRegistry $registry,
    ) {
        parent::__construct(
            $registry,
            filters: [
                'custom' => true,
                'model.custom' => true,
                'model.type' => 'llm',
            ]
        );
    }

    /**
     * @throws RuntimeException
     */
    #[Override]
    public function generateCompletion(Model $model, array $params = []): Generator
    {
        $prompt = $params['prompt'] ?? '';

        $body = [
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $prompt
                ],
            ],
            'temperature' => (int)($params['temperature'] ?? 1),
            'stream' => true,
            'stream_options' => [
                'include_usage' => true
            ]
        ];

        $config = $this->getModelConfig($model);
        $body = $this->helper->prepareChatCompletionsBody($model, $body, $config);

        // A short rewrite does not need the model to think first: Gemini Flash
        // spends ~1,100 reasoning tokens (13 s) on five words otherwise.
        if (($params['reasoning'] ?? null) === false) {
            $profile = $config['capabilities']['reasoning'] ?? null;
            if ($this->client->usesOpenRouter($model)) {
                $body['reasoning'] = ['enabled' => false];
            } elseif (is_array($profile) && ($profile['mode'] ?? 'intrinsic') !== 'intrinsic') {
                $body['reasoning_effort'] = 'none';
            }
        }

        if (isset($params['max_tokens'])) {
            $body['max_tokens'] = max(1, (int) $params['max_tokens']);
        }

        $resp = $this->client->sendRequest(
            $model,
            'POST',
            '/chat/completions',
            $body,
            timeout: isset($params['timeout']) ? (float) $params['timeout'] : null,
        );

        $inputTokensCount = 0;
        $outputTokensCount = 0;

        $stream = new StreamResponse($resp);
        foreach ($stream as $item) {
            $usage = $this->helper->findUsageObject($item);
            if ($usage) {
                $inputTokensCount += $this->helper->billableInputTokens($usage, $body['model'] ?? '');
                $outputTokensCount += $usage->completion_tokens ?? 0;
            }

            $choice = $item->choices[0] ?? null;

            if (!$choice) {
                continue;
            }

            if (isset($choice->delta->content)) {
                yield new TextDeltaPart($choice->delta->content);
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

        $cost = new CreditCount($inputCost->value + $outputCost->value);

        return $cost;
    }

    #[Override]
    public function complete(
        Model $model,
        string $instructions,
        string $input,
        int $maxTokens = 512,
    ): TextCompletionResponse {
        $body = [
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
            'max_tokens' => max(1, $maxTokens),
        ];

        $body = $this->helper->prepareChatCompletionsBody(
            $model,
            $body,
            $this->getModelConfig($model)
        );

        $resp = $this->client->sendRequest($model, 'POST', '/chat/completions', $body);

        $data = json_decode($resp->getBody()->getContents());
        $usage = $this->helper->findUsageObject($data);

        $inputTokens = $usage
            ? $this->helper->billableInputTokens($usage, $body['model'] ?? '')
            : 0;

        $inputCost = $this->calc->calculate(
            $inputTokens,
            $model,
            CostCalculator::INPUT
        );

        $outputCost = $this->calc->calculate(
            $usage->completion_tokens ?? 0,
            $model,
            CostCalculator::OUTPUT
        );

        $cost = new CreditCount($inputCost->value + $outputCost->value);
        $text = $data->choices[0]->message->content ?? '';

        return new TextCompletionResponse(trim((string) $text), $cost);
    }
}
