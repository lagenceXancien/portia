<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Model;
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
    private ReasoningSummaryTitleExtractor $reasoningTitles;

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private MessageHistoryBuilder $history,
        private InstructionsBuilder $instructions,
        private ToolCollection $tools,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
    ) {
        parent::__construct($registry, 'openai', 'llm');
        $this->reasoningTitles = new ReasoningSummaryTitleExtractor();
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $user = $message->getUser();

        $inputTokensCount = 0;
        $outputTokensCount = 0;
        $toolCost = new CreditCount(0);
        $this->reasoningTitles->reset();

        $input = $this->history->buildInput($message);

        $body = [
            'safety_identifier' => (string) $user->getId()->getValue(),
            'prompt_cache_key' => (string) $user->getId()->getValue(),
            'input' => $input,
            'model' => $model->value,
            'stream' => $this->supportsStreaming($model),
        ];

        $config = $this->getModelConfig($model);
        if (isset($config['capabilities']['reasoning'])) {
            $mode = $config['capabilities']['reasoning']['mode'];

            if ($mode === 'intrinsic') {
                // Reasoning is always on; no API parameters needed.
            } elseif (
                !isset($params['reasoning'])
                || $params['reasoning'] === false
                || $params['reasoning'] === Effort::NONE->value
            ) {
                $body['reasoning'] = [
                    'effort' => Effort::NONE->value,
                ];
            } else {
                $body['reasoning'] = [
                    'summary' => 'auto',
                ];

                $effort = Effort::tryFrom((string) $params['reasoning']);
                if ($effort) {
                    $body['reasoning']['effort'] = $effort->value;
                }
            }
        }

        $tools = $this->getTools($message);
        if ($tools) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }

        $instructions = $this->instructions->build($message);
        if ($instructions) {
            $body['instructions'] = $instructions;
        }

        $continue = true;
        $toolRounds = 0;
        while ($continue) {
            $resp = $this->client->sendRequest('POST', '/v1/responses', $body);
            $stream = new StreamResponse($resp);

            $calls = [];
            $reasoning = [];

            foreach ($stream as $data) {
                $type = $data->type ?? null;

                if ($type === 'response.completed') {
                    $inputTokensCount += $data->response->usage->input_tokens ?? 0;
                    $outputTokensCount += $data->response->usage->output_tokens ?? 0;

                    if (!$this->client->hasCustomKey()) {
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
                        $total = new CreditCount(
                            (float) $inputCost->value
                                + (float) $outputCost->value
                                + (float) $toolCost->value
                        );
                        yield new UsagePart($total);
                    }

                    continue;
                }

                if ($type === 'response.output_text.delta') {
                    yield new TextDeltaPart($data->delta ?? '');
                    continue;
                }

                if ($type === 'response.reasoning_summary_part.added') {
                    $this->reasoningTitles->onSummaryPartAdded();
                    continue;
                }

                if ($type === 'response.reasoning_summary_text.delta') {
                    yield from $this->reasoningTitles->onSummaryTextDelta(
                        $data->delta ?? ''
                    );
                    continue;
                }

                if (
                    $type === 'response.output_item.done'
                    && ($data->item->type ?? null) === 'reasoning'
                ) {
                    $reasoning[] = $data->item;
                    continue;
                }

                if (
                    $type === 'response.output_item.done'
                    && ($data->item->type ?? null) === 'function_call'
                ) {
                    $calls[] = $data->item;
                    continue;
                }
            }

            if ($calls) {
                if (++$toolRounds > max(1, min(20, $this->maxToolRounds))) {
                    throw new \RuntimeException('Maximum tool execution rounds exceeded.');
                }
                $body['input'] = array_merge($body['input'], $reasoning, $calls);
            }

            $continue = false;
            foreach ($calls as $call) {
                $arguments = json_decode($call->arguments, true) ?? [];
                $callId = $call->call_id ?? uniqid('call_', true);
                yield new ToolCallPart($callId, $call->name, $arguments);

                $tool = $this->tools->find($call->name);
                if (!$tool) {
                    $content = 'The requested tool is not available.';
                    yield new ToolResultPart($callId, $call->name, $arguments, $content);
                    $body['input'][] = [
                        'type' => 'function_call_output',
                        'status' => 'completed',
                        'output' => $content,
                        'call_id' => $callId,
                    ];
                    $continue = true;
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

                    if ($this->client->hasCustomKey()) {
                        yield new UsagePart($toolCost);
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
                        yield new UsagePart(new CreditCount(
                            (float) $inputCost->value
                                + (float) $outputCost->value
                                + (float) $toolCost->value
                        ));
                    }

                    yield from (new ToolResponseStream())->attachments($cr);

                    $content = $cr->content;
                } catch (CallException $th) {
                    $handledInUi = $th->isHandledInUi();
                    $content = $th->getMessage();
                }

                yield new ToolResultPart($callId, $call->name, $arguments, $content);

                $body['input'][] = [
                    'type' => 'function_call_output',
                    'status' => 'completed',
                    'output' => $content,
                    'call_id' => $callId,
                ];

                if ($handledInUi) {
                    $continue = false;
                    break;
                }

                $continue = true;
            }
        }

        if ($this->client->hasCustomKey()) {
            // Provider tokens are paid directly by the workspace, but tools
            // backed by platform services must still consume platform credit.
            return $toolCost;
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
                'type' => 'function',
                'name' => $key,
                'parameters' => $tool->getDefinitions(),
                'description' => $tool->getDescription(),
            ];
        }

        return $tools;
    }
}
