<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Cohere;

use Ai\Application\Services\Context\ModelContextBudget;
use Ai\Application\Services\Context\WorkingContext;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Generator;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Psr\Log\LoggerInterface;

class MessageService extends AbstractBaseService implements MessageServiceInterface
{
    private array $aliases = [
        'command-r' => 'command-r-08-2024',
        'command-r-plus' => 'command-r-plus-08-2024'
    ];

    private WorkingContextBuilder $workingContext;

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
        private ?LoggerInterface $logger = null,
        ?WorkingContextBuilder $workingContext = null,
    ) {
        parent::__construct($registry, 'cohere', 'llm');
        $this->workingContext = $workingContext ?? new WorkingContextBuilder(
            budgets: new ModelContextBudget($registry),
        );
    }

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $knowledgeCitations = new \Ai\Application\Services\WorkspaceKnowledgeCitationScope();
        $inputTokensCount = 0;
        $outputTokensCount = 0;
        $toolCost = new CreditCount(0);

        $messages = $this->buildMessageHistory($message, model: $model);

        $body = [
            'stream' => $this->supportsStreaming($model),
            'model' => $this->aliases[$model->value] ?? $model->value,
            'messages' => $messages,
        ];

        $config = $this->getModelConfig($model);
        if (isset($config['capabilities']['reasoning'])) {
            // Legacy boolean profiles represented always-on reasoning before
            // structured reasoning modes were introduced.
            $profile = $config['capabilities']['reasoning'];
            $mode = is_array($profile)
                ? ($profile['mode'] ?? 'intrinsic')
                : 'intrinsic';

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
            } else {
                $body['thinking'] = [
                    'type' => 'enabled',
                ];

                $effort = Effort::tryFrom((string) $params['reasoning']);
                if ($effort) {
                    $body['thinking']['token_budget'] = $effort->toBudgetTokens();
                }
            }
        }

        $supported = [
            'command-a-plus-05-2026',
            'command-a-reasoning-08-2025',
            'command-a-03-2025',
            'command-r-plus',
            'command-r',
            'command-r7b-12-2024',
        ];

        if (in_array($model->value, $supported)) {
            $tools = $this->getTools($message, $model);

            if ($tools) {
                $body['tools'] = $tools;
            }
        }

        $toolRounds = 0;
        $finalRound = false;
        $suspended = null;

        while (true) {
            $resp = $this->client->sendRequest('POST', '/chat', $body);
            $stream = new StreamResponse($resp);

            $calls = [];
            $content = '';
            $reasoningSectionStarted = false;

            foreach ($stream as $data) {
                $type = $data->type ?? null;

                if ($type == 'content-start' || $type == 'content-delta') {
                    if (isset($data->delta->message->content->thinking)) {
                        if (!$reasoningSectionStarted) {
                            yield new ReasoningSectionStartPart(0, null);
                            $reasoningSectionStarted = true;
                        }

                        yield new ReasoningDeltaPart(
                            $data->delta->message->content->thinking,
                            0
                        );
                    }

                    if (isset($data->delta->message->content->text)) {
                        $chunk = $data->delta->message->content->text;
                        $content .= $chunk;
                        yield new TextDeltaPart($chunk);
                    }

                    continue;
                }

                if ($type == 'message-end') {
                    $inputTokensCount += $data->delta->usage->billed_units->input_tokens ?? 0;
                    $outputTokensCount += $data->delta->usage->billed_units->output_tokens ?? 0;
                    continue;
                }

                if ($type == 'tool-call-start') {
                    $calls[$data->index] = $data->delta->message->tool_calls;
                    continue;
                }

                if ($type == 'tool-plan-delta') {
                    if (!$reasoningSectionStarted) {
                        yield new ReasoningSectionStartPart(0, null);
                        $reasoningSectionStarted = true;
                    }

                    yield new ReasoningDeltaPart($data->delta->message->tool_plan, 0);
                    continue;
                }

                if ($type == 'tool-call-delta') {
                    $calls[$data->index]->function->arguments .= $data->delta->message->tool_calls->function->arguments;
                    continue;
                }
            }

            if (!$calls || $finalRound) {
                // No call, or tools were withdrawn and the model still asked
                // for one: stop with what it has.
                break;
            }

            if (++$toolRounds > max(1, min(20, $this->maxToolRounds, (int) ($params['max_tool_rounds'] ?? $this->maxToolRounds)))) {
                // Cap reached: one more request without tools, so the model
                // answers from what it gathered instead of failing the message.
                unset($body['tools']);
                $finalRound = true;
                continue;
            }

            $executedCalls = 0;
            $body['messages'][] = [
                'role' => 'assistant',
                'content' => $content,
                'tool_calls' => $calls
            ];

            $stopAfterToolCall = false;
            $interactive = [];

            // Two passes. Order within a batch is the model's, not ours, so an
            // interactive call sitting first must not cost the model the tools
            // it asked for alongside it: resolve everything resolvable here,
            // suspend afterwards.
            foreach ($calls as $call) {
                $tool = $this->tools->find($call->function->name);

                if ($tool instanceof InteractiveToolInterface) {
                    $interactive[] = [
                        'id' => (string) ($call->id ?? uniqid('call_', true)),
                        'name' => (string) $call->function->name,
                        'params' => json_decode($call->function->arguments, true) ?? [],
                    ];
                    continue;
                }

                $arguments = json_decode($call->function->arguments, true) ?? [];
                $callId = $call->id ?? uniqid('call_', true);
                yield new ToolCallPart($callId, $call->function->name, $arguments);

                if (!$tool || ++$executedCalls > ToolCollection::MAX_CALLS_PER_TURN) {
                    $content = $tool
                        ? 'Skipped: at most ' . ToolCollection::MAX_CALLS_PER_TURN
                            . ' tool calls per turn. Ask again for the rest if still needed.'
                        : 'The requested tool is not available.';
                    $content = $knowledgeCitations->normalize($call->function->name, $content);
                    yield new ToolResultPart(
                        $callId,
                        $call->function->name,
                        $arguments,
                        $content
                    );
                    $body['messages'][] = [
                        'role' => 'tool',
                        'tool_call_id' => $callId,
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
                        'tool' => $call->function->name,
                        'exception' => $th,
                    ]);
                    $content = sprintf(
                        'The "%s" tool broke down: nothing came back. '
                            . 'Try another way if there is one; otherwise '
                            . 'answer with what you have and say what is missing.',
                        $call->function->name
                    );
                }

                $content = $knowledgeCitations->normalize($call->function->name, $content);
                yield new ToolResultPart($callId, $call->function->name, $arguments, $content);

                if ($handledInUi) {
                    $stopAfterToolCall = true;
                    break;
                }

                $body['messages'][] = [
                    'role' => 'tool',
                    'tool_call_id' => $call->id,
                    'content' => $content,
                ];
            }

            if ($stopAfterToolCall) {
                break;
            }

            if ($interactive) {
                // The user resolves this one. Break out so the usage below is
                // still reported, then hand the call to the UI and end the
                // turn. Only the first suspends — a message carries at most one
                // pending interactive part.
                $suspended = $interactive[0];
                break;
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

        yield new UsagePart(
            new CreditCount(
                (float) $inputCost->value
                    + (float) $outputCost->value
                    + (float) $toolCost->value
            )
        );

        if ($suspended) {
            // Persist the call pending. The answer arrives as a separate
            // request that resumes generation from this message.
            yield new ToolCallPart(
                $suspended['id'],
                $suspended['name'],
                $suspended['params']
            );
        }
    }

    /**
     * Splits an assistant turn's tool calls into the call list and the matching
     * tool messages, in the shape this service already speaks mid-loop.
     *
     * Without this the history carries text only, so a tool call and its result
     * vanish on the next turn — which breaks any tool whose answer has to
     * survive into a later turn, clarifying questions above all.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function expandToolParts(MessageEntity $message, ?WorkingContext $context = null): array
    {
        if ($message->getRole()->value !== 'assistant') {
            return [[], []];
        }

        $calls = [];
        $results = [];

        foreach ($message->getParts()->all() as $part) {
            if (!$part instanceof ToolPart) {
                continue;
            }

            // A call still waiting on the user has no result yet. Sending it
            // without one leaves the model waiting too.
            if ($part->result === null) {
                continue;
            }

            $projectedResult = $context !== null
                ? ($context->projectToolResult($message, $part) ?? $part->result)
                : $part->result;

            $calls[] = [
                'id' => $part->id,
                'type' => 'function',
                'function' => [
                    'name' => $part->name,
                    'arguments' => json_encode($part->params),
                ],
            ];

            $results[] = [
                'role' => 'tool',
                'tool_call_id' => $part->id,
                'content' => $projectedResult,
            ];
        }

        return [$calls, $results];
    }

    private function buildMessageHistory(
        MessageEntity $message,
        ?int $maxMessages = null,
        ?int $maxImages = null,
        ?Model $model = null,
        ?WorkingContext $context = null,
    ): array {
        $model ??= $message->getModel();
        $context ??= $this->workingContext->build(
            $message,
            model: $model,
            maxMessages: $maxMessages,
        );
        $maxImages ??= $context->images();

        $messages = [];
        $imageModels = [
            'command-a-vision-07-2025',
            'c4ai-aya-vision-32b',
            'c4ai-aya-expanse-32b',
        ];

        $imageCount = 0;
        for ($i = count($context->messages) - 1; $i >= 0; $i--) {
            $current = $context->messages[$i];
            [$toolCalls, $toolResults] = $this->expandToolParts($current, $context);
            $text = $current->getModelText();
            if ($text) {
                // Carried in the message rather than emitted as its own system
                // entry, which landed after the very turn it belonged to.
                $text = $this->withQuote($text, $current->getQuote());

                $content = [];

                $content[] = [
                    'type' => 'text',
                    'text' => $text,
                ];

                if (
                    $current->getRole()->value == 'user'
                    && in_array($model->value, $imageModels)
                ) {
                    foreach ($current->getImages() as $img) {
                        if ($imageCount >= $maxImages) {
                            break;
                        }

                        try {
                            $imgContent = $this->fs->getFileContents($img);

                            $content[] = [
                                'type' => 'image_url',
                                'image_url' => [
                                    'url' => 'data:'
                                        . 'image/' .  $img->getExtension()
                                        . ';base64,'
                                        . base64_encode($imgContent)
                                ]
                            ];

                            $imageCount++;
                        } catch (Throwable $th) {
                            // Unable to load image
                        }
                    }
                }

                if ($toolCalls) {
                    array_splice($messages, 0, 0, $toolResults);

                    // One assistant message carrying both the text and the
                    // calls, matching what this service sends mid-loop.
                    array_unshift($messages, [
                        'role' => 'assistant',
                        'content' => $content,
                        'tool_calls' => $toolCalls,
                    ]);
                } else {
                    array_unshift($messages, [
                        'role' => $current->getRole()->value,
                        'content' => $content
                    ]);
                }
            } elseif ($toolCalls) {
                // An assistant turn can be nothing but a tool call.
                array_splice($messages, 0, 0, $toolResults);
                array_unshift($messages, [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => $toolCalls,
                ]);
            }
        }

        $compactionBlock = $context->formatCompactionBlock();
        if ($compactionBlock !== null) {
            array_unshift($messages, [
                'role' => 'user',
                'content' => [[
                    'type' => 'text',
                    'text' => $compactionBlock,
                ]],
            ]);
        }

        $personalization = $this->personalization->build($message);
        if ($personalization) {
            array_unshift($messages, [
                'role' => 'system',
                'content' => $personalization
            ]);
        }

        $assistant = $message->getAssistant();
        if ($assistant) {
            if ($assistant->getInstructions()->value) {
                array_unshift($messages, [
                    'role' => 'system',
                    'content' => $assistant->getInstructions()->value
                ]);
            }
        }

        // Add system instructions from tools
        foreach ($this->tools->getSystemInstructionsForMessage($message, $model) as $instructions) {
            $messages[] = [
                'role' => 'system',
                'content' => $instructions
            ];
        }

        return $messages;
    }

    /** Appends the quoted passage to the message it was written alongside. */
    private function withQuote(string $text, Quote $quote): string
    {
        if (!$quote->value) {
            return $text;
        }

        return $text
            . "\n\nThe user is referring to this in particular:\n"
            . $quote->value;
    }

    private function getTools(MessageEntity $message, ?Model $model = null): array
    {
        $tools = [];

        foreach ($this->tools->getToolsForMessage($message, $model) as $key => $tool) {
            $tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => $key,
                    'description' => $tool->getDescription(),
                    'parameters' => $tool->getDefinitions()
                ]
            ];
        }

        return $tools;
    }
}
