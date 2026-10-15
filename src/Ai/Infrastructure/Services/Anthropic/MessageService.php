<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Anthropic;

use Ai\Infrastructure\Services\Tools\HandoverTools;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolArgsPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\ToolStartPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\PartialArguments;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Psr\Log\LoggerInterface;
use Throwable;

class MessageService extends AbstractBaseService implements
    MessageServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private MessageHistoryBuilder $history,
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
        private ?LoggerInterface $logger = null,
    ) {
        parent::__construct($registry, 'anthropic', 'llm');
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $knowledgeCitations = new \Ai\Application\Services\WorkspaceKnowledgeCitationScope();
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
            // Legacy boolean profiles represented always-on reasoning before
            // structured reasoning modes were introduced.
            $profile = $config['capabilities']['reasoning'];
            $mode = is_array($profile)
                ? ($profile['mode'] ?? 'intrinsic')
                : 'intrinsic';

            if ($mode === 'intrinsic') {
                // Thinking is always on and can't be disabled; only the
                // effort is up to the user.
                $body['thinking'] = [
                    'type' => 'adaptive',
                    'display' => 'summarized',
                ];

                $effort = Effort::tryFrom((string) ($params['reasoning'] ?? ''));
                if ($effort && $effort !== Effort::NONE) {
                    $body['output_config'] = ['effort' => $effort->value];
                }
            } elseif (
                !isset($params['reasoning'])
                || $params['reasoning'] === false
                || $params['reasoning'] === Effort::NONE->value
            ) {
                $body['thinking'] = [
                    'type' => is_array($profile) ? ($profile['off'] ?? 'disabled') : 'disabled',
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

        $tools = $this->getTools($message, $model);
        if ($tools && $model->value !== 'claude-3-opus-20240229') {
            $body['tools'] = $tools;
            $body['tool_choice'] = ['type' => 'auto'];
        }

        $systemMessages = [];

        $assistant = $message->getAssistant();
        if ($assistant && $assistant->getInstructions()->value) {
            $systemMessages[] = $assistant->getInstructions()->value;
        }

        $personalization = $this->personalization->build($message);
        if ($personalization) {
            $systemMessages[] = $personalization;
        }

        // Add system instructions from tools
        foreach ($this->tools->getSystemInstructionsForMessage($message, $model) as $instructions) {
            $systemMessages[] = $instructions;
        }

        if ($systemMessages) {
            $body['system'] = implode("\n\n", $systemMessages);
        }

        $continue = true;
        $toolRounds = 0;
        $finalRound = false;
        $handedOver = false;
        while ($continue) {
            $resp = $this->client->sendRequest('POST', '/v1/messages', $body);
            $stream = new StreamResponse($resp);

            $requestInput = 0;
            $requestOutput = 0;

            // Every content block of this assistant turn, keyed by stream
            // index. When the model calls a tool the whole turn is sent back
            // verbatim (thinking with its signature, text, tool_use), which is
            // what the Messages API requires before it accepts tool results.
            /** @var array<int,\stdClass> $blocks */
            $blocks = [];

            /**
             * One argument reader per call, keyed the same way as the calls
             * themselves. Kept apart from them because the call objects are
             * handed back to the API verbatim as the assistant's turn.
             *
             * @var array<int, PartialArguments>
             */
            $readers = [];

            foreach ($stream as $data) {
                /** @var \stdClass $data */
                $type = $data->type ?? null;

                if ($type === 'error') {
                    throw new ApiException($data->error->message);
                }

                if ($type === 'content_block_start') {
                    $index = (int) ($data->index ?? 0);
                    $blockType = $data->content_block->type ?? null;

                    if ($blockType === 'tool_use' && !isset($blocks[$index])) {
                        $call = new \stdClass();
                        $call->type = 'tool_use';
                        $call->id = (string) ($data->content_block->id ?? '');
                        $call->name = (string) ($data->content_block->name ?? '');
                        // Streamed responses start with an empty object and
                        // fill `input` through input_json_delta; the JSON
                        // path hands the encoded arguments here directly.
                        $call->input = is_string($data->content_block->input ?? null)
                            ? $data->content_block->input
                            : '';
                        $blocks[$index] = $call;
                        $readers[$index] = new PartialArguments();

                        // The name is known here; the input follows as
                        // input_json_delta. Announce the call now so the
                        // UI is not silent while a large argument streams.
                        yield new ToolStartPart(
                            $call->id !== '' ? $call->id : (string) $index,
                            $call->name
                        );
                    } elseif ($blockType === 'thinking') {
                        $blocks[$index] = (object) ['type' => 'thinking', 'thinking' => '', 'signature' => ''];
                        yield new ReasoningSectionStartPart(0, null);
                    } elseif ($blockType === 'redacted_thinking') {
                        $blocks[$index] = (object) [
                            'type' => 'redacted_thinking',
                            'data' => (string) ($data->content_block->data ?? ''),
                        ];
                    } elseif ($blockType === 'text') {
                        $blocks[$index] = (object) ['type' => 'text', 'text' => ''];
                    }
                }

                if ($type === 'content_block_delta') {
                    $index = (int) ($data->index ?? 0);
                    $deltaType = $data->delta->type ?? '';

                    if ($deltaType === 'thinking_delta') {
                        $delta = $data->delta->thinking ?? '';
                        if (isset($blocks[$index]->thinking)) {
                            $blocks[$index]->thinking .= $delta;
                        }
                        if ($delta !== '') {
                            yield new ReasoningDeltaPart($delta, 0);
                        }
                        continue;
                    }

                    if ($deltaType === 'signature_delta') {
                        if (isset($blocks[$index]->signature)) {
                            $blocks[$index]->signature = (string) ($data->delta->signature ?? '');
                        }
                        continue;
                    }

                    if ($deltaType === 'text_delta') {
                        $content = $data->delta->text ?? '';
                        // The JSON (non-streamed) path emits text deltas
                        // without a content_block_start.
                        $blocks[$index] ??= (object) ['type' => 'text', 'text' => ''];
                        if (isset($blocks[$index]->text)) {
                            $blocks[$index]->text .= $content;
                        }
                        if ($content !== '') {
                            yield new TextDeltaPart($content);
                        }
                        continue;
                    }

                    if ($deltaType === 'input_json_delta') {
                        if (($blocks[$index]->type ?? null) === 'tool_use') {
                            $call = $blocks[$index];
                            $call->input .= (string) ($data->delta->partial_json ?? '');

                            // The arguments the model has finished writing, if
                            // any are new. Enough of them land early to say
                            // what is being written long before the writing is
                            // over — which is what the UI needs to stand in
                            // for it in the right shape.
                            $args = isset($readers[$index])
                                ? $readers[$index]->read((string) $call->input)
                                : null;

                            if ($args !== null) {
                                yield new ToolArgsPart(
                                    $call->id !== '' ? $call->id : (string) $index,
                                    $call->name,
                                    $args,
                                    $readers[$index]->isDone()
                                );
                            }
                        }
                    }

                    continue;
                }

                // Usage arrives cumulative *within one request*: input on
                // message_start, output growing on each message_delta. Every
                // tool round is a new request, so a fresh count used to
                // overwrite the previous rounds and under-bill the answer.
                if ($type === 'message_start') {
                    $requestInput = $data->message->usage->input_tokens ?? $requestInput;
                    continue;
                }

                if ($type === 'message_delta') {
                    $requestInput = $data->usage->input_tokens ?? $requestInput;
                    $requestOutput = $data->usage->output_tokens ?? $requestOutput;

                    if (!$this->client->hasCustomKey()) {
                        yield new UsagePart(
                            $this->calculateCost(
                                $cumulativeInput + $requestInput,
                                $cumulativeOutput + $requestOutput,
                                $toolCost,
                                $model
                            )
                        );
                    }
                }
            }

            $cumulativeInput += $requestInput;
            $cumulativeOutput += $requestOutput;

            ksort($blocks);
            $calls = array_filter($blocks, fn(\stdClass $block): bool => $block->type === 'tool_use');

            if ($calls && $finalRound) {
                // Past the cap only a hand-over may still run, once: any other tool, it stops with what it has.
                if ($handedOver || !HandoverTools::only($calls)) {
                    break;
                }
                $handedOver = true;
                unset($body['tools'], $body['tool_choice']);
            } elseif ($calls && ++$toolRounds > max(1, min(20, $this->maxToolRounds, (int) ($params['max_tool_rounds'] ?? $this->maxToolRounds)))) {
                // Cap reached: one more request with only the hand-over tools, so the model answers from what it
                // gathered, hands the work to an Agent or asks (agent-08, 02/10: eight connectors read, then silence).
                $handover = HandoverTools::keep($body['tools'] ?? []);
                if ($handover !== []) {
                    $body['tools'] = $handover;
                } else {
                    unset($body['tools'], $body['tool_choice']);
                }
                $finalRound = true;
                continue;
            }

            $contents = [];
            $continue = false;
            $executedCalls = 0;
            $interactive = [];

            // Two passes. Order within a batch is the model's, not ours, so an
            // interactive call sitting first must not cost the model the tools
            // it asked for alongside it: resolve everything resolvable here,
            // suspend afterwards.
            foreach ($calls as $call) {
                $decoded = json_decode((string) $call->input);
                $call->input = is_object($decoded) ? $decoded : new \stdClass();

                $name = (string) $call->name;
                $tool = $this->tools->find($name);

                if ($tool instanceof InteractiveToolInterface) {
                    $interactive[] = [
                        'id' => $call->id ?: uniqid('call_', true),
                        'name' => $name,
                        'params' => json_decode(json_encode($call->input), true) ?? [],
                    ];
                    continue;
                }

                $arguments = json_decode(json_encode($call->input), true);
                $callId = $call->id ?: uniqid('call_', true);
                yield new ToolCallPart($callId, $call->name, $arguments);

                if (!$tool || ++$executedCalls > ToolCollection::MAX_CALLS_PER_TURN) {
                    $content = $tool
                        ? 'Skipped: at most ' . ToolCollection::MAX_CALLS_PER_TURN
                            . ' tool calls per turn. Ask again for the rest if still needed.'
                        : 'The requested tool is not available.';
                    $content = $knowledgeCitations->normalize($call->name, $content);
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
                    $cr = $tool instanceof MessageContextToolInterface
                        ? $tool->callForMessage($message, $model, $message->getAssistant(), $arguments)
                        : $tool->call(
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

                    $content = ToolCollection::clip($cr->content);
                } catch (CallException $th) {
                    $handledInUi = $th->isHandledInUi();
                    $content = $th->getMessage();
                } catch (GenerationCancelledException | InsufficientCreditsException | UsageLimitException $th) {
                    // The client hung up, or billing said no: not a tool failure.
                    throw $th;
                } catch (Throwable $th) {
                    // A broken tool must not cost the user the whole answer: hand
                    // the model a failure result and let it finish with what it has.
                    $this->logger?->error('Chat tool call failed.', [
                        'tool' => $call->name,
                        'exception' => $th,
                    ]);
                    $content = sprintf(
                        'The "%s" tool failed and returned no result. '
                            . 'Answer with what you already have and tell the user it was unavailable.',
                        $call->name
                    );
                }

                $content = $knowledgeCitations->normalize($call->name, $content);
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

            if ($interactive) {
                // The user resolves this one. Persist it pending and end the
                // turn; the answer arrives as a separate request that resumes
                // from this message. Only the first suspends — a message
                // carries at most one pending interactive part.
                $call = $interactive[0];

                yield new ToolCallPart(
                    $call['id'],
                    $call['name'],
                    $call['params']
                );

                return;
            }

            if ($contents) {
                $body['messages'][] = [
                    'role' => 'assistant',
                    'content' => $this->assistantTurn($blocks),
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

    /**
     * The assistant turn as the Messages API accepts it back: blocks in
     * stream order, thinking only when signed (an unsigned thinking block is
     * rejected, and thinking must precede tool_use), no empty text block.
     *
     * @param array<int,\stdClass> $blocks
     * @return list<\stdClass>
     */
    private function assistantTurn(array $blocks): array
    {
        ksort($blocks);
        $turn = [];

        foreach ($blocks as $block) {
            if ($block->type === 'thinking' && $block->signature === '') {
                continue;
            }
            if ($block->type === 'text' && $block->text === '') {
                continue;
            }
            $turn[] = $block;
        }

        return $turn;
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

    private function getTools(MessageEntity $message, ?Model $model = null): array
    {
        $tools = [];

        foreach ($this->tools->getToolsForMessage($message, $model) as $key => $tool) {
            $tools[] = [
                'name' => $key,
                'description' => $tool->getDescription(),
                'input_schema' => $tool->getDefinitions(),
            ];
        }

        return $tools;
    }
}
