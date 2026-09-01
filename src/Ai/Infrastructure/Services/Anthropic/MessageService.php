<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Anthropic;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;

class MessageService extends AbstractBaseService implements
    MessageServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private MessageHistoryBuilder $history,
        private ToolCollection $tools,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
    ) {
        parent::__construct($registry, 'anthropic', 'llm');
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $toolCost = new CreditCount(0);
        $cumulativeInput = 0;
        $cumulativeOutput = 0;

        $messages = $this->history->buildMessages($message);

        $config = $this->getModelConfig($model);
        $maxTokens = isset($config['specs']['max_output_tokens'])
            ? (int) $config['specs']['max_output_tokens']
            : 16384;

        $body = [
            'messages' => $messages,
            'model' => $model->value,
            'stream' => $this->supportsStreaming($model),
            'max_tokens' => $maxTokens,
        ];

        if (isset($config['capabilities']['reasoning'])) {
            $mode = $config['capabilities']['reasoning']['mode'];

            if ($mode === 'intrinsic') {
                // Reasoning is always on; no API parameters needed.
            } elseif (
                !isset($params['reasoning'])
                || $params['reasoning'] === false
                || $params['reasoning'] === Effort::NONE->value
            ) {
                $body['thinking'] = [
                    'type' => 'disabled',
                ];
            } elseif ($mode === 'extended') {
                $effort = Effort::tryFrom((string) $params['reasoning']);

                if ($effort) {
                    $body['thinking'] = [
                        'type' => 'enabled',
                        'budget_tokens' => $effort->toBudgetTokens(),
                        'display' => 'summarized',
                    ];
                } elseif ($params['reasoning'] === true) {
                    $body['thinking'] = [
                        'type' => 'enabled',
                        'budget_tokens' => 16000,
                        'display' => 'summarized',
                    ];
                }
            } else {
                $body['thinking'] = [
                    'type' => 'adaptive',
                    'display' => 'summarized',
                ];

                $effort = Effort::tryFrom((string) $params['reasoning']);
                if ($effort) {
                    $body['output_config'] = [];
                    $body['output_config']['effort'] = $effort->value;
                }
            }
        }

        if (isset($body['thinking']['budget_tokens'])) {
            $budget = (int) $body['thinking']['budget_tokens'];
            $maxBudget = max(1024, $maxTokens - 1024);

            if ($budget > $maxBudget) {
                $body['thinking']['budget_tokens'] = $maxBudget;
            }
        }

        $tools = $this->getTools($message);
        if ($tools && $model->value !== 'claude-3-opus-20240229') {
            $body['tools'] = $tools;
            $body['tool_choice'] = ['type' => 'auto'];
        }

        $systemMessages = [];

        $assistant = $message->getAssistant();
        if ($assistant && $assistant->getInstructions()->value) {
            $systemMessages[] = $assistant->getInstructions()->value;
        }

        // Add system instructions from tools
        foreach ($this->tools->getSystemInstructionsForMessage($message) as $instructions) {
            $systemMessages[] = $instructions;
        }

        if ($systemMessages) {
            $body['system'] = implode("\n\n", $systemMessages);
        }

        $continue = true;
        $toolRounds = 0;
        while ($continue) {
            $resp = $this->client->sendRequest('POST', '/v1/messages', $body);
            $stream = new StreamResponse($resp);

            /** @var array<int,\stdClass> $calls */
            $calls = [];

            foreach ($stream as $data) {
                /** @var \stdClass $data */
                $type = $data->type ?? null;

                if ($type === 'error') {
                    throw new ApiException($data->error->message);
                }

                if ($type === 'content_block_start') {
                    if (
                        isset($data->content_block->type)
                        && $data->content_block->type === 'tool_use'
                    ) {
                        $index = (int) ($data->index ?? 0);
                        if (!isset($calls[$index])) {
                            $call = new \stdClass();
                            $call->id = (string) ($data->content_block->id ?? '');
                            $call->name = (string) ($data->content_block->name ?? '');
                            $call->input = '';
                            $calls[$index] = $call;
                        }
                    }

                    if (
                        isset($data->content_block->type)
                        && $data->content_block->type === 'thinking'
                    ) {
                        yield new ReasoningSectionStartPart(0, null);
                    }
                }

                if ($type === 'content_block_delta') {
                    if (($data->delta->type ?? '') === 'thinking_delta') {
                        $delta = $data->delta->thinking ?? '';
                        if ($delta !== '') {
                            yield new ReasoningDeltaPart($delta, 0);
                        }
                        continue;
                    }

                    if (($data->delta->type ?? '') === 'text_delta') {
                        $content = $data->delta->text ?? '';
                        if ($content !== '') {
                            yield new TextDeltaPart($content);
                        }
                        continue;
                    }

                    if (($data->delta->type ?? '') === 'input_json_delta') {
                        $index = (int) ($data->index ?? 0);
                        if (isset($calls[$index])) {
                            $calls[$index]->input .= (string) ($data->delta->partial_json ?? '');
                        }
                    }

                    continue;
                }

                if ($type === 'message_delta') {
                    $cumulativeInput = $data->usage->input_tokens ?? $cumulativeInput;
                    $cumulativeOutput = $data->usage->output_tokens ?? $cumulativeOutput;

                    if (!$this->client->hasCustomKey()) {
                        yield new UsagePart(
                            $this->calculateCost(
                                $cumulativeInput,
                                $cumulativeOutput,
                                $toolCost,
                                $model
                            )
                        );
                    }
                }
            }

            if ($calls && ++$toolRounds > max(1, min(20, $this->maxToolRounds))) {
                throw new \RuntimeException('Maximum tool execution rounds exceeded.');
            }

            $contents = [];
            $continue = false;

            foreach ($calls as $call) {
                $decoded = json_decode((string) $call->input);
                $call->input = is_object($decoded) ? $decoded : new \stdClass();

                $arguments = json_decode(json_encode($call->input), true);
                $callId = $call->id ?? uniqid('call_', true);
                yield new ToolCallPart($callId, $call->name, $arguments);

                $tool = $this->tools->find($call->name);
                if (!$tool) {
                    $content = 'The requested tool is not available.';
                    yield new ToolResultPart($callId, $call->name, $arguments, $content);
                    $contents[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $callId,
                        'content' => $content,
                    ];
                    continue;
                }

                $handledInUi = false;
                try {
                    $cr = $tool->call(
                        $message->getConversation(),
                        $message->getConversation()->getWorkspace(),
                        $message->getUser() ?? $message->getConversation()->getUser(),
                        $message->getAssistant(),
                        $arguments
                    );

                    $toolCost = new CreditCount(
                        (float) $cr->cost->value + (float) $toolCost->value
                    );

                    yield new UsagePart(
                        $this->client->hasCustomKey()
                            ? $toolCost
                            : $this->calculateCost(
                                $cumulativeInput,
                                $cumulativeOutput,
                                $toolCost,
                                $model
                            )
                    );

                    yield from (new ToolResponseStream())->attachments($cr);

                    $content = $cr->content;
                } catch (CallException $th) {
                    $handledInUi = $th->isHandledInUi();
                    $content = $th->getMessage();
                }

                yield new ToolResultPart($callId, $call->name, $arguments, $content);

                if ($handledInUi) {
                    $contents = [];
                    $continue = false;
                    break;
                }

                $contents[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $callId,
                    'content' => $content,
                ];
            }

            if ($contents) {
                $body['messages'][] = [
                    'role' => 'assistant',
                    'content' => array_values($calls),
                ];

                $body['messages'][] = [
                    'role' => 'user',
                    'content' => array_values($contents),
                ];

                $continue = true;
            }
        }

        if ($this->client->hasCustomKey()) {
            return $toolCost;
        }

        return $this->calculateCost(
            $cumulativeInput,
            $cumulativeOutput,
            $toolCost,
            $model
        );
    }

    private function calculateCost(
        int $inputTokens,
        int $outputTokens,
        CreditCount $toolCost,
        Model $model,
    ): CreditCount {
        $inputCost = $this->calc->calculate(
            $inputTokens,
            $model,
            CostCalculator::INPUT
        );
        $outputCost = $this->calc->calculate(
            $outputTokens,
            $model,
            CostCalculator::OUTPUT
        );

        return new CreditCount(
            (float) $inputCost->value
                + (float) $outputCost->value
                + (float) $toolCost->value
        );
    }

    private function getTools(MessageEntity $message): array
    {
        $tools = [];

        foreach ($this->tools->getToolsForMessage($message) as $key => $tool) {
            $tools[] = [
                'name' => $key,
                'description' => $tool->getDescription(),
                'input_schema' => $tool->getDefinitions(),
            ];
        }

        return $tools;
    }
}
