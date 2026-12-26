<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Ollama;

use Ai\Application\Services\Context\ModelContextBudget;
use Ai\Application\Services\Context\TokenEstimator;
use Ai\Application\Services\Context\WorkingContext;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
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
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Traversable;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Psr\Log\LoggerInterface;

class MessageService implements MessageServiceInterface
{
    /** @var string[] */
    private array $models = [];
    private array $modelConfigs = [];

    private WorkingContextBuilder $workingContext;

    public function __construct(
        private Client $client,
        private Gpt3Tokenizer $tokenizer,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
        private ModelRegistry $registry,
        private ?LoggerInterface $logger = null,
        ?WorkingContextBuilder $workingContext = null,
    ) {
        $this->workingContext = $workingContext ?? new WorkingContextBuilder(
            budgets: new ModelContextBudget($registry),
            estimator: new TokenEstimator($this->tokenizer),
        );
        // Find the Ollama provider in the directory array
        foreach ($this->registry['directory'] as $provider) {
            if (($provider['key'] ?? null) === 'ollama') {
                foreach ($provider['models'] ?? [] as $model) {
                    if ($model['type'] === 'llm') {
                        $this->models[] = trim($model['key']);
                        $this->modelConfigs[trim($model['key'])] = $model;
                    }
                }

                break;
            }
        }
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return in_array($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        foreach ($this->models as $model) {
            yield new Model($model);
        }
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
        $messages = $this->buildMessageHistory(
            $message,
            null,
            model: $model,
        );

        $streaming = $this->supportsStreaming($model);

        $body = [
            // Remove the ollama/ prefix as this prefix added to identify the provider
            'model' => preg_replace('/^ollama\//', '', trim($model->value)),
            'messages' => $messages,
            'stream' => $streaming,
        ];

        $config = $this->modelConfigs[$model->value];

        if (isset($config['capabilities']['reasoning'])) {
            $mode = $config['capabilities']['reasoning']['mode'];

            if ($mode === 'intrinsic') {
                // Reasoning is always on; no API parameters needed.
            } elseif (
                !isset($params['reasoning'])
                || $params['reasoning'] === false
                || $params['reasoning'] === Effort::NONE->value
            ) {
                $body['think'] = false;
            } else {
                $body['think'] = true;
            }
        }

        if (($config['capabilities']['function_calling'] ?? false)) {
            $tools = $this->getTools($message, $model);
            if ($tools) {
                $body['tools'] = $tools;
                $body['stream'] = false;
            }
        }

        $resp = $this->client->sendRequest('POST', '/api/chat', $body);
        $stream = new StreamResponse($resp);

        $calls = [];
        foreach ($stream as $data) {
            if (isset($data->prompt_eval_count)) {
                $inputTokensCount += $data->prompt_eval_count ?? 0;
            }

            if (isset($data->eval_count)) {
                $outputTokensCount += $data->eval_count ?? 0;
            }

            $msg = $data->message ?? null;

            if (!$msg) {
                continue;
            }

            yield new TextDeltaPart($msg->content ?? '');

            if (isset($msg->tool_calls)) {
                $calls = array_merge($calls, $msg->tool_calls);
            }
        }

        if ($calls) {
            // $body['messages'] = []; // Clear messages
            $body['messages'][] = [
                'role' => 'assistant',
                'content' => "",
                'tool_calls' => $calls
            ];
        }

        $callAgain = false;
        $executedCalls = 0;
        $suspended = null;
        $interactive = [];

        // Two passes. Order within a batch is the model's, not ours, so an
        // interactive call sitting first must not cost the model the tools it
        // asked for alongside it: resolve everything resolvable here, suspend
        // afterwards.
        foreach ($calls as $call) {
            $tool = $this->tools->find($call->function->name);

            if ($tool instanceof InteractiveToolInterface) {
                $interactive[] = [
                    'id' => (string) ($call->id ?? uniqid('call_', true)),
                    'name' => (string) $call->function->name,
                    'params' => (array) $call->function->arguments,
                ];
                continue;
            }

            $arguments = (array) $call->function->arguments;
            $callId = $call->id ?? uniqid('call_', true);
            yield new ToolCallPart($callId, $call->function->name, $arguments);

            if (!$tool || ++$executedCalls > ToolCollection::MAX_CALLS_PER_TURN) {
                $content = $tool
                    ? 'Skipped: at most ' . ToolCollection::MAX_CALLS_PER_TURN
                        . ' tool calls per turn. Ask again for the rest if still needed.'
                    : 'The requested tool is not available.';
                yield new ToolResultPart(
                    $callId,
                    $call->function->name,
                    $arguments,
                    $content
                );
                $body['messages'][] = ['role' => 'tool', 'content' => $content];
                $callAgain = true;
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

            $body['messages'][] = [
                'role' => 'tool',
                'content' => $content
            ];

            if ($handledInUi) {
                $callAgain = false;
                break;
            }

            $callAgain = true;
        }

        if ($interactive) {
            // The user resolves this one, so there is nothing to send back to
            // the model yet. Only the first suspends — a message carries at
            // most one pending interactive part.
            $suspended = $interactive[0];
            $callAgain = false;
        }

        if ($callAgain) {
            $body['stream'] = $streaming;
            $resp = $this->client->sendRequest('POST', '/api/chat', $body);

            $stream = new StreamResponse($resp);

            foreach ($stream as $data) {
                if (isset($data->prompt_eval_count)) {
                    $inputTokensCount += $data->prompt_eval_count ?? 0;
                }

                if (isset($data->eval_count)) {
                    $outputTokensCount += $data->eval_count ?? 0;
                }

                $message = $data->message ?? null;

                if (!$message) {
                    continue;
                }

                yield new TextDeltaPart($message->content ?? '');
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
                'content' => $projectedResult,
            ];
        }

        return [$calls, $results];
    }

    private function buildMessageHistory(
        MessageEntity $message,
        ?int $maxContextTokens = null,
        ?int $maxMessages = null,
        ?int $maxImages = null,
        ?Model $model = null,
        ?WorkingContext $context = null,
    ): array {
        $context ??= $this->workingContext->build(
            $message,
            model: $model,
            maxContextTokens: $maxContextTokens,
            maxMessages: $maxMessages,
        );
        $maxImages ??= $context->images();

        $tokenLimit = $maxContextTokens ?? $context->budget->effectiveInputBudget;
        $messages = [];
        $inputTokensCount = 0;
        $imageCount = 0;

        for ($i = count($context->messages) - 1; $i >= 0; $i--) {
            $current = $context->messages[$i];
            [$toolCalls, $toolResults] = $this->expandToolParts($current, $context);
            $text = $current->getModelText();
            if ($text) {
                // Carried in the message rather than emitted as its own system
                // entry, so the passage stays attached to its turn.
                $text = $this->withQuote($text, $current->getQuote());

                $tokens = 0;
                $images = [];

                if ($current->getRole()->value == 'user') {
                    foreach ($current->getImages() as $img) {
                        if ($imageCount >= $maxImages) {
                            break;
                        }

                        try {
                            $imgContent = $this->fs->getFileContents($img);
                            $images[] = base64_encode($imgContent);

                            $imageCount++;
                        } catch (Throwable $th) {
                            // Unable to load image
                        }
                    }
                }

                $tokens += $this->workingContext->estimator()->estimateText($text);
                foreach ($toolResults as $tr) {
                    $tokens += $this->workingContext->estimator()->estimateText((string) ($tr['content'] ?? ''));
                }

                if ($messages !== [] && $tokens + $inputTokensCount > $tokenLimit) {
                    break;
                }

                $inputTokensCount += $tokens;

                if ($toolCalls) {
                    array_splice($messages, 0, 0, $toolResults);
                }

                $msg = [
                    'role' => $current->getRole()->value,
                    'content' => $text
                ];

                if ($images) {
                    $msg['images'] = $images;
                }

                if ($toolCalls) {
                    // One assistant message carrying both the text and the
                    // calls, matching what this service sends mid-loop.
                    $msg['tool_calls'] = $toolCalls;
                }

                array_unshift($messages, $msg);
            } elseif ($toolCalls) {
                $tokens = 0;
                foreach ($toolResults as $tr) {
                    $tokens += $this->workingContext->estimator()->estimateText((string) ($tr['content'] ?? ''));
                }
                if ($messages !== [] && $tokens + $inputTokensCount > $tokenLimit) {
                    break;
                }
                $inputTokensCount += $tokens;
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
                'content' => $compactionBlock,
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

        if ($messages && end($messages)['role'] === 'system') {
            $messages[] = [
                'role' => 'assistant',
                'content' => ''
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

    private function supportsStreaming(Model $model): bool
    {
        $config = $this->modelConfigs[$model->value] ?? null;

        return (bool) ($config['capabilities']['streaming'] ?? true);
    }
}
