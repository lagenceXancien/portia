<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Infrastructure\Services\Tools\HandoverTools;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolArgsPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\ToolStartPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\PartialArguments;
use Ai\Infrastructure\Services\PromptCacheTokenCalculator;
use Ai\Infrastructure\Services\TurnContextFormatter;
use Ai\Infrastructure\Services\Tools\ExternalSchemaToolInterface;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ParkedCalls;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolListChangingInterface;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Billing\Domain\Exceptions\UsageLimitException;
use Psr\Log\LoggerInterface;
use Throwable;

class MessageService extends AbstractBaseService implements
    MessageServiceInterface
{
    private ReasoningSummaryTitleExtractor $reasoningTitles;
    private PromptCacheTokenCalculator $cacheTokens;

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private MessageHistoryBuilder $history,
        private InstructionsBuilder $instructions,
        private ToolCollection $tools,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
        private ?LoggerInterface $logger = null,
        ?PromptCacheTokenCalculator $cacheTokens = null,
    ) {
        parent::__construct($registry, 'openai', 'llm');
        $this->reasoningTitles = new ReasoningSummaryTitleExtractor();
        $this->cacheTokens = $cacheTokens ?? new PromptCacheTokenCalculator();
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $knowledgeCitations = new \Ai\Application\Services\WorkspaceKnowledgeCitationScope();
        $user = $message->getOwner();

        $inputTokensCount = 0.0;
        $outputTokensCount = 0;
        $toolCost = new CreditCount(0);
        $this->reasoningTitles->reset();

        $config = $this->getModelConfig($model);
        $input = $this->history->buildInput(
            $message,
            withImages: in_array('image', $config['modalities']['input'] ?? ['image'], true),
            model: $model,
        );

        $body = [
            'safety_identifier' => (string) $user->getId()->getValue(),
            'prompt_cache_key' => 'conv:' . (string) $message->getConversation()->getId()->getValue(),
            'input' => $input,
            'model' => $model->value,
            'stream' => $this->supportsStreaming($model),
        ];

        if (isset($config['capabilities']['reasoning'])) {
            // Legacy boolean profiles represented always-on reasoning before
            // structured reasoning modes were introduced.
            $profile = $config['capabilities']['reasoning'];
            $mode = is_array($profile)
                ? ($profile['mode'] ?? 'intrinsic')
                : 'intrinsic';

            if ($mode === 'intrinsic') {
                // Reasoning is always on and can't be disabled; only the
                // effort is up to the user.
                $body['reasoning'] = [
                    'summary' => 'auto',
                ];

                $effort = Effort::tryFrom((string) ($params['reasoning'] ?? ''));
                if ($effort && $effort !== Effort::NONE) {
                    $body['reasoning']['effort'] = $effort->value;
                }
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

        $tools = $this->getTools($message, $model);
        if ($tools) {
            $body['tools'] = $tools;
            $body['tool_choice'] = 'auto';
        }

        $instructionSplit = $this->instructions->buildSplit($message, $model);
        $instructions = $instructionSplit->staticInstructions !== []
            ? implode("\n\n", $instructionSplit->staticInstructions)
            : null;
        if ($instructions) {
            $body['instructions'] = $instructions;
        }
        if ($instructionSplit->dynamicTurnContext !== []) {
            $body['input'] = (new TurnContextFormatter())->attachToOpenAiInput(
                $body['input'],
                $instructionSplit->dynamicTurnContext,
            );
        }

        $continue = true;
        $toolRounds = 0;
        $finalRound = false;
        $handedOver = false;
        while ($continue) {
            $resp = $this->client->sendRequest('POST', '/v1/responses', $body);
            $stream = new StreamResponse($resp);

            $calls = [];
            $reasoning = [];

            /**
             * Calls whose arguments are still streaming, keyed by the id the
             * argument deltas carry — which is the item's, while the call is
             * announced and answered under its call id.
             *
             * @var array<string, array{id: string, name: string, buffer: string, reader: PartialArguments}>
             */
            $writing = [];

            foreach ($stream as $data) {
                $type = $data->type ?? null;

                // A stream that ends with `response.failed` used to look like
                // a clean end: nothing was billed and the truncated text was
                // saved as a complete answer.
                if ($type === 'response.failed' || $type === 'error') {
                    throw new ApiException(
                        $data->response->error->message
                            ?? $data->error->message
                            ?? 'The provider reported a failed response.'
                    );
                }

                if ($type === 'response.completed' || $type === 'response.incomplete') {
                    if (isset($data->response->usage) && is_object($data->response->usage)) {
                        $inputTokensCount += $this->cacheTokens->billableForOpenAiResponses($data->response->usage);
                    }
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

                    if ($type === 'response.incomplete') {
                        // Usage is real and billed; the reader must know the
                        // answer stopped short (max tokens, content filter).
                        yield new ErrorPart(
                            sprintf(
                                'The answer was cut short by the provider (%s).',
                                $data->response->incomplete_details->reason ?? 'unknown reason'
                            ),
                            'generation_incomplete',
                            true
                        );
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
                    $type === 'response.output_item.added'
                    && ($data->item->type ?? null) === 'function_call'
                ) {
                    // The name is known here; the arguments stream in after.
                    // Announce the call now so the UI is not silent while a
                    // large argument is written.
                    $id = (string) ($data->item->call_id ?? $data->item->id ?? '');
                    $name = (string) ($data->item->name ?? '');

                    $writing[(string) ($data->item->id ?? $id)] = [
                        'id' => $id,
                        'name' => $name,
                        'buffer' => '',
                        'reader' => new PartialArguments(),
                    ];

                    yield new ToolStartPart($id, $name);
                    continue;
                }

                // The arguments as the model writes them. Only read from, not
                // assembled here — the finished call arrives whole in
                // `response.output_item.done` either way. Enough of them land
                // early to say what is being written long before the writing
                // is over, which is what the UI needs to stand in for it in
                // the right shape.
                if ($type === 'response.function_call_arguments.delta') {
                    $key = (string) ($data->item_id ?? '');

                    if (isset($writing[$key])) {
                        $writing[$key]['buffer'] .= (string) ($data->delta ?? '');

                        $args = $writing[$key]['reader']->read(
                            $writing[$key]['buffer']
                        );

                        if ($args !== null) {
                            yield new ToolArgsPart(
                                $writing[$key]['id'],
                                $writing[$key]['name'],
                                $args,
                                $writing[$key]['reader']->isDone()
                            );
                        }
                    }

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
                $body['input'] = array_merge($body['input'], $reasoning, $calls);
                foreach ($calls as $call) {
                    $body['input'][] = [
                        'type' => 'function_call_output',
                        'status' => 'completed',
                        'output' => ParkedCalls::NO_STEP_LEFT,
                        'call_id' => (string) $call->call_id,
                    ];
                }
                continue;
            }

            if ($calls) {
                $body['input'] = array_merge($body['input'], $reasoning, $calls);
            }

            $continue = false;
            $executedCalls = 0;
            $interactive = [];

            // Two passes. Order within a batch is the model's, not ours, so an
            // interactive call sitting first must not cost the model the tools
            // it asked for alongside it: resolve everything resolvable here,
            // suspend afterwards.
            foreach ($calls as $call) {
                $tool = $this->tools->find($call->name);

                if ($tool instanceof InteractiveToolInterface) {
                    $interactive[] = [
                        'id' => (string) ($call->call_id ?? uniqid('call_', true)),
                        'name' => (string) $call->name,
                        'params' => json_decode($call->arguments, true) ?? [],
                    ];
                    continue;
                }

                $arguments = json_decode($call->arguments, true) ?? [];
                $callId = $call->call_id ?? uniqid('call_', true);
                yield new ToolCallPart($callId, $call->name, $arguments);

                if (!$tool || ++$executedCalls > ToolCollection::MAX_CALLS_PER_TURN) {
                    $content = $tool
                        ? 'Skipped: at most ' . ToolCollection::MAX_CALLS_PER_TURN
                            . ' tool calls per turn. Ask again for the rest if still needed.'
                        : 'The requested tool is not available.';
                    $content = $knowledgeCitations->normalize($call->name, $content);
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
                        'The "%s" tool broke down: nothing came back. '
                            . 'Try another way if there is one; otherwise '
                            . 'answer with what you have and say what is missing.',
                        $call->name
                    );
                }

                $content = $knowledgeCitations->normalize($call->name, $content);
                yield new ToolResultPart($callId, $call->name, $arguments, $content);

                if ($tool instanceof ToolListChangingInterface) {
                    $body['tools'] = $this->getTools($message, $model);
                }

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

            if ($interactive) {
                // The user resolves these. Persist them pending and end the
                // turn; the answer arrives as a separate request that resumes
                // from this message.
                foreach (ParkedCalls::of($interactive, $this->tools) as $call) {
                    yield new ToolCallPart($call['id'], $call['name'], $call['params']);
                }

                return;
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

    private function getTools(MessageEntity $message, ?Model $model = null): array
    {
        $tools = [];

        foreach ($this->tools->getToolsForMessage($message, $model) as $key => $tool) {
            $tools[] = [
                'type' => 'function',
                'name' => $key,
                'parameters' => $tool->getDefinitions(),
                'description' => $tool->getDescription(),
            ] + ($tool instanceof ExternalSchemaToolInterface ? ['strict' => false] : []);
        }

        return $tools;
    }
}
