<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Application\Services\Context\ModelContextBudget;
use Ai\Application\Services\Context\TokenEstimator;
use Ai\Application\Services\Context\WorkingContext;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Infrastructure\Services\Tools\HandoverTools;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ParkedCalls;
use Ai\Infrastructure\Services\Tools\ToolListChangingInterface;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\TurnContextFormatter;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Generator;
use Easy\Container\Attributes\Inject;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Log\LoggerInterface;

class MessageService extends AbstractBaseService implements
    MessageServiceInterface
{
    /** Seconds a fusion request may stay silent: the ceiling of every call. */
    private const FUSION_TIMEOUT = 600.0;

    private const REASONING_EFFORTS = [
        'minimal',
        'low',
        'medium',
        'high',
        'xhigh',
        'max',
    ];

    private WorkingContextBuilder $workingContext;

    public function __construct(
        private Client $client,
        private Gpt3Tokenizer $tokenizer,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
        private Helper $helper,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
        private ?LoggerInterface $logger = null,
        ?WorkingContextBuilder $workingContext = null,
    ) {
        parent::__construct(
            $registry,
            filters: [
                'custom' => true,
                'model.custom' => true,
                'model.type' => 'llm',
            ]
        );
        $this->workingContext = $workingContext ?? new WorkingContextBuilder(
            budgets: new ModelContextBudget($registry),
            estimator: new TokenEstimator($this->tokenizer),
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
        $messages = $this->buildMessageHistory(
            $message,
            null,
            model: $model,
        );

        $config = $this->getModelConfig($model);

        $body = [
            'messages' => $messages,
            'stream' => true,
            'stream_options' => [
                'include_usage' => true
            ]
        ];

        $body = $this->helper->prepareChatCompletionsBody($model, $body, $config);
        $reasoningProfile = $config['capabilities']['reasoning'] ?? null;
        if ($reasoningProfile) {
            // Legacy boolean profiles represented always-on reasoning before
            // structured reasoning modes were introduced.
            $mode = is_array($reasoningProfile)
                ? ($reasoningProfile['mode'] ?? 'intrinsic')
                : 'intrinsic';

            $effort = $this->resolveReasoningEffort($params['reasoning'] ?? null);

            if ($mode !== 'intrinsic') {
                $body['reasoning_effort'] = $effort;
            } elseif ($effort !== 'none' && !empty($reasoningProfile['effort']['options'])) {
                // Always thinks, but at the level asked (13/10: Claude Opus latest via OpenRouter,
                // 228 reasoning tokens at low, 2 000 at max, still thinking at none).
                $body['reasoning_effort'] = $effort;
            }
        }

        if ($config && ($config['capabilities']['function_calling'] ?? false)) {
            $tools = $this->getTools($message, $model);
            if ($tools) {
                $body['tools'] = $tools;
                $body['tool_choice'] = 'auto';
            }
        }

        if ($this->isFusionRequest($config)) {
            $body['stream'] = false;
            unset($body['stream_options']);

            // Several models answer, then one merges them: nothing arrives before
            // the end, so the call may stay silent beyond the two-minute idle limit
            // of streamed calls; the ten-minute ceiling of every call still holds (C2-23).
            $resp = $this->client->sendRequest(
                $model,
                'POST',
                '/chat/completions',
                $body,
                timeout: self::FUSION_TIMEOUT,
            );
            $data = json_decode(
                $resp->getBody()->getContents(),
                flags: JSON_THROW_ON_ERROR
            );

            $usage = $this->helper->findUsageObject($data);
            if ($usage) {
                $inputTokensCount += $this->helper->billableInputTokens($usage, $body['model'] ?? '');
                $outputTokensCount += $usage->completion_tokens ?? 0;
            }

            $content = $this->extractResponseContent($data);
            if ($content !== '') {
                yield new TextDeltaPart($content);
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
                (float) ($inputCost->value ?? 0)
                + (float) ($outputCost->value ?? 0)
                + (float) ($toolCost->value ?? 0)
            );
        }

        $continue = true;
        $toolRounds = 0;
        $wroteAny = false;
        $finalRound = false;
        $handedOver = false;
        $nudged = false;
        $suspended = [];
        while ($continue) {
            $wroteText = false;
            $written = '';
            $calls = [];
            $isReasoning = false;
            $reasoningContent = '';
            $reasoningDetails = [];
            $reasoningSectionStarted = false;
            $citations = [];
            $streamAttempts = 0;

            while (true) {
                $receivedData = false;

                try {
                    $resp = $this->client->sendRequest($model, 'POST', '/chat/completions', $body);
                    $stream = new StreamResponse($resp);

                    foreach ($stream as $data) {
                        $receivedData = true;
                        $usage = $this->helper->findUsageObject($data);

                        if ($usage) {
                            $inputTokensCount += $this->helper->billableInputTokens($usage, $body['model'] ?? '');
                            $outputTokensCount += $usage->completion_tokens ?? 0;
                        }

                        if (isset($data->citations)) {
                            foreach ($data->citations as $citation) {
                                $citations[] = $citation;
                            }
                        }

                        $choice = $data->choices[0] ?? null;

                        if (!$choice) {
                            continue;
                        }

                        $contentToken = $this->extractChoiceContent($choice);
                        if ($contentToken !== null) {
                            $token = $contentToken;
                            $trimmedToken = trim($token);
                            $startsReasoning = str_starts_with($trimmedToken, '<think>');
                            $endsReasoning = str_ends_with($trimmedToken, '</think>');

                            if ($startsReasoning) {
                                $isReasoning = true;
                                if (!$reasoningSectionStarted) {
                                    yield new ReasoningSectionStartPart(0, null);
                                    $reasoningSectionStarted = true;
                                }
                                $token = preg_replace('/^\s*<think>\s*/', '', $token, 1) ?? '';
                            }

                            if ($endsReasoning) {
                                $token = preg_replace('/\s*<\/think>\s*$/', '', $token, 1) ?? '';
                            }

                            if ($token !== '') {
                                // Check for citation references like [1], [2], etc.
                                // Process all citation references in the token
                                $pattern = '/\[(\d+)\]/';
                                if (preg_match_all($pattern, $token, $matches, PREG_SET_ORDER)) {
                                    foreach ($matches as $match) {
                                        $index = (int)$match[1] - 1; // Convert to zero-based index
                                        if (isset($citations[$index])) {
                                            // Replace [n] with markdown link
                                            $citation = $citations[$index];
                                            $linkText = "[{$match[1]}]";
                                            $url = $citation;
                                            $markdownLink = "[$linkText]($url)";
                                            $token = str_replace($match[0], $markdownLink, $token);
                                        }
                                    }
                                }

                                if ($isReasoning) {
                                    $reasoningContent .= $token;
                                    yield new ReasoningDeltaPart($token, 0);
                                } else {
                                    $wroteText = $wroteText || trim($token) !== '';
                                    $written .= $token;
                                    yield new TextDeltaPart($token);
                                }
                            }

                            if ($endsReasoning) {
                                $isReasoning = false;
                            }
                        }

                        if (isset($choice->delta->reasoning_content)) {
                            $token = $this->appendReasoningToken(
                                $choice->delta->reasoning_content,
                                $reasoningContent
                            );

                            if ($token) {
                                if (!$reasoningSectionStarted) {
                                    yield new ReasoningSectionStartPart(0, null);
                                    $reasoningSectionStarted = true;
                                }
                                yield new ReasoningDeltaPart($token, 0);
                            }
                        } elseif (isset($choice->delta->reasoning)) {
                            $token = $this->appendReasoningToken(
                                $choice->delta->reasoning,
                                $reasoningContent
                            );

                            if ($token) {
                                if (!$reasoningSectionStarted) {
                                    yield new ReasoningSectionStartPart(0, null);
                                    $reasoningSectionStarted = true;
                                }
                                yield new ReasoningDeltaPart($token, 0);
                            }
                        }

                        if (isset($choice->delta->reasoning_details)) {
                            $this->appendReasoningDetails(
                                $choice->delta->reasoning_details,
                                $reasoningDetails
                            );
                        }

                        if (isset($choice->message->reasoning_details)) {
                            $this->appendReasoningDetails(
                                $choice->message->reasoning_details,
                                $reasoningDetails
                            );
                        }

                        $this->collectToolCallsFromChoice($choice, $calls);
                    }

                    break;
                } catch (ApiException | NetworkExceptionInterface $th) {
                    if ($this->shouldRetryStream($th, $receivedData, $streamAttempts)) {
                        $streamAttempts++;
                        usleep(250000 * $streamAttempts);
                        continue;
                    }

                    throw $th;
                }
            }

            $wroteAny = $wroteAny || $wroteText;
            $calls = $this->normalizeToolCalls($calls);
            if (!$calls && $reasoningContent !== '') {
                $calls = $this->extractDsmlToolCalls($reasoningContent);
                if ($calls) {
                    $reasoningContent = '';
                    $reasoningDetails = [];
                }
            }

            // A turn must never end in silence (04/10, « comment on the first
            // project »: tools read, then a last round that asked for one more
            // read, and the person saw nothing). One more request, no tools,
            // asking for the answer or for what blocked it.
            $silent = !$wroteText && $toolRounds > 0
                && (!$calls || ($finalRound && ($handedOver || !HandoverTools::only($calls))));
            if ($silent && !$nudged) {
                $nudged = true;
                $finalRound = true;
                unset($body['tools'], $body['tool_choice']);
                $body['messages'][] = ['role' => 'user', 'content' => 'Answer me now in plain text, in my language, from what you already found. '
                    . 'If you could not do what I asked, say what blocked you and what I can do. Do not call any tool.'];
                continue;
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
                $body['messages'][] = $this->createAssistantToolMessage(
                    $calls,
                    $reasoningContent,
                    $reasoningDetails,
                    $written
                );
                foreach ($calls as $call) {
                    $body['messages'][] = [
                        'role' => 'tool',
                        'tool_call_id' => $call->id,
                        'content' => ParkedCalls::NO_STEP_LEFT,
                    ];
                }
                continue;
            }

            if ($calls) {
                $body['messages'][] = $this->createAssistantToolMessage(
                    $calls,
                    $reasoningContent,
                    $reasoningDetails,
                    $written
                );
            }

            $continue = false;
            $executedCalls = 0;
            $interactive = [];
            $listChanged = false;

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
                        'params' => json_decode($call->function->arguments ?? '{}', true) ?? [],
                    ];
                    continue;
                }

                $callId = (string) ($call->id ?? uniqid('call_', true));
                $arguments = json_decode($call->function->arguments ?? '{}', true) ?? [];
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
                        'content' => $content,
                        'tool_call_id' => $callId,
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
                        (float) ($cr->cost->value ?? 0)
                        + (float) ($toolCost->value ?? 0)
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
                        (float) ($inputCost->value ?? 0)
                        + (float) ($outputCost->value ?? 0)
                        + (float) ($toolCost->value ?? 0)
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
                yield new ToolResultPart(
                    $callId,
                    $call->function->name,
                    $arguments,
                    $content
                );

                $body['messages'][] = [
                    'role' => 'tool',
                    'content' => $content,
                    'tool_call_id' => $callId
                ];

                if ($handledInUi) {
                    $continue = false;
                    // Essai 15/12: Opus wrote its answer in its thinking, then only the follow-up chips: the person
                    // read nothing. The chips stay; one more request, without tools, asks for the answer itself.
                    if (!$wroteAny && !$nudged) {
                        $nudged = true;
                        $finalRound = true;
                        $continue = true;
                        unset($body['tools'], $body['tool_choice']);
                        $body['messages'][] = ['role' => 'user', 'content' => 'Answer me now in plain text, in my language, from what you already found. '
                            . 'If you could not do what I asked, say what blocked you and what I can do. Do not call any tool.'];
                    }
                    break;
                }

                $listChanged = $listChanged || $tool instanceof ToolListChangingInterface;
                $continue = true;
            }

            // A connected app's actions were just loaded: the next round offers them.
            if ($listChanged && isset($body['tools'])) {
                $body['tools'] = $this->getTools($message, $model);
                $listChanged = false;
            }

            if ($interactive) {
                // The user resolves these. Break out so the usage below is
                // still reported, then hand the calls to the UI and end the
                // turn.
                $suspended = ParkedCalls::of($interactive, $this->tools);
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

        // Persist the calls pending. The answer arrives as a separate
        // request that resumes generation from this message.
        foreach ($suspended as $call) {
            yield new ToolCallPart($call['id'], $call['name'], $call['params']);
        }

        return new CreditCount(
            (float) ($inputCost->value ?? 0)
            + (float) ($outputCost->value ?? 0)
            + (float) ($toolCost->value ?? 0)
        );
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
    /**
     * Un tour assistant avec outils, rejoué dans l'ordre où il s'est produit :
     * texte et appels, leurs résultats, puis le texte écrit après eux. Tout
     * rassembler dans un seul message plaçait la réponse finale avant les
     * résultats qui la fondent (vu avec call_agent, 22/09).
     *
     * @return list<array<string,mixed>>
     */
    private function toolTurn(MessageEntity $message, ?WorkingContext $context = null): array
    {
        $turn = [];
        $text = '';
        $calls = [];
        $results = [];
        $flush = function () use (&$turn, &$text, &$calls, &$results): void {
            if ($calls !== []) {
                // Le texte et les appels d'une même étape restent un seul
                // message : deux messages assistant de suite feraient intervenir
                // la réparation d'alternance plus bas.
                $turn[] = ['role' => 'assistant', 'content' => $text !== '' ? $text : null, 'tool_calls' => $calls];
                array_push($turn, ...$results);
            } elseif ($text !== '') {
                $turn[] = ['role' => 'assistant', 'content' => $text];
            }
            $text = '';
            $calls = [];
            $results = [];
        };

        foreach ($message->getParts()->all() as $part) {
            if ($part instanceof TextPart && trim($part->text) !== '') {
                if ($results !== []) { $flush(); }
                $text .= ($text !== '' ? "\n\n" : '') . $part->text;
            } elseif ($part instanceof ToolPart && $part->result !== null) {
                $projectedResult = $context !== null
                    ? ($context->projectToolResult($message, $part) ?? $part->result)
                    : $part->result;
                $calls[] = ['id' => $part->id, 'type' => 'function', 'function' => ['name' => $part->name, 'arguments' => self::arguments($part->params)]];
                $results[] = ['role' => 'tool', 'content' => $projectedResult, 'tool_call_id' => $part->id];
            }
        }
        $flush();

        return $turn;
    }

    /**
     * A call's arguments as the provider expects them: an object, even empty.
     * json_encode([]) gives « [] », which Gemini refuses for the whole request
     * (04/10: « Unknown name args … cannot start list » when the chat resumed
     * after a refused action).
     */
    private static function arguments(mixed $params): string
    {
        return is_array($params) && $params === [] ? '{}' : (string) json_encode($params, JSON_UNESCAPED_UNICODE);
    }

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
                    'arguments' => self::arguments($part->params),
                ],
            ];

            $results[] = [
                'role' => 'tool',
                'content' => $projectedResult,
                'tool_call_id' => $part->id,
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
            $plain = (string) $current->getModelText();
            // A screenshot sent without a word still asks something: the user's
            // images ride on a turn that has no text, as in the OpenAI and
            // Anthropic builders.
            $images = $current->getRole()->value == 'user' ? $current->getImages() : [];
            if ($plain !== '' || $images !== []) {
                $plain = $this->withQuote($plain, $current->getQuote());

                $tokens = 0;

                if ($current->getRole()->value == 'assistant') {
                    $content = $plain;
                } else {
                    $content = [];

                    if ($current->getRole()->value == 'user') {
                        foreach ($images as $img) {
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
                                $tokens += $this->calcualteImageToken(
                                    $img->getWidth()->value,
                                    $img->getHeight()->value
                                );
                            } catch (Throwable $th) {
                                // Unable to load image
                            }
                        }
                    }

                    if ($plain !== '') {
                        $content[] = [
                            'type' => 'text',
                            'text' => $plain
                        ];
                    }
                }

                $tokens += $plain !== '' ? $this->workingContext->estimator()->estimateText($plain) : 0;
                foreach ($toolResults as $tr) {
                    $tokens += $this->workingContext->estimator()->estimateText((string) ($tr['content'] ?? ''));
                }

                if ($messages !== [] && $tokens + $inputTokensCount > $tokenLimit) {
                    break;
                }

                $inputTokensCount += $tokens;

                if ($toolCalls) {
                    // Le texte suit ses appels dans l'ordre où il a été écrit.
                    array_splice($messages, 0, 0, $this->toolTurn($current, $context));
                } elseif ($content !== []) {
                    // Empty only when its images could not be read: nothing to send.
                    array_unshift($messages, [
                        'role' => $current->getRole()->value,
                        'content' => $content
                    ]);
                }
            } elseif ($toolCalls) {
                // An assistant turn can be nothing but a tool call.
                $tokens = 0;
                foreach ($toolResults as $tr) {
                    $tokens += $this->workingContext->estimator()->estimateText((string) ($tr['content'] ?? ''));
                }
                if ($messages !== [] && $tokens + $inputTokensCount > $tokenLimit) {
                    break;
                }
                $inputTokensCount += $tokens;
                array_splice($messages, 0, 0, $this->toolTurn($current, $context));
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

        // Add system instructions from tools (static in system prefix, volatile
        // per-turn context attached to the latest user message for Prompt Caching).
        $dynamicTurnContext = [];
        $toolSplit = $this->tools->splitSystemInstructionsForMessage($message, $model);
        if ($toolSplit !== null) {
            foreach ($toolSplit->staticInstructions as $instructions) {
                $messages[] = [
                    'role' => 'system',
                    'content' => $instructions
                ];
            }
            $dynamicTurnContext = $toolSplit->dynamicTurnContext;
        } else {
            foreach ($this->tools->getSystemInstructionsForMessage($message, $model) as $instructions) {
                $messages[] = [
                    'role' => 'system',
                    'content' => $instructions
                ];
            }
        }

        // Combine all system messages
        /** @var list<string> $systemMessages */
        $systemMessages = [];
        $nonSystemMessages = [];

        foreach ($messages as $msg) {
            // Only ever built from strings above, but a user turn carries an
            // array of content parts — say so, so the implode below stays
            // provably safe.
            if ($msg['role'] === 'system' && is_string($msg['content'])) {
                $systemMessages[] = $msg['content'];
            } else {
                $nonSystemMessages[] = $msg;
            }
        }

        $finalMessages = [];
        if ($systemMessages) {
            $finalMessages[] = [
                'role' => 'system',
                'content' => implode("\n\n", $systemMessages)
            ];
        }

        $assembled = $this->appendAlternatingMessages(
            $finalMessages,
            $nonSystemMessages
        );

        if ($dynamicTurnContext !== []) {
            $assembled = (new TurnContextFormatter())->attachToChatCompletionsMessages(
                $assembled,
                $dynamicTurnContext,
            );
        }

        return $assembled;
    }

    /**
     * @param list<array{role: string, content: mixed}> $messages
     * @param list<array{role: string, content: mixed}> $sequence
     *
     * @return list<array{role: string, content: mixed}>
     */
    private function appendAlternatingMessages(
        array $messages,
        array $sequence
    ): array {
        $lastRole = null;
        foreach ($sequence as $message) {
            // Tool results belong to the preceding assistant turn and must not
            // alter the user/assistant alternation state.
            if ($message['role'] === 'tool') {
                $messages[] = $message;
                continue;
            }

            if ($lastRole === $message['role']) {
                $messages[] = [
                    'role' => $message['role'] === 'user'
                        ? 'assistant'
                        : 'user',
                    'content' => 'Please continue.'
                ];
            }

            $messages[] = $message;
            $lastRole = $message['role'];
        }

        // Custom chat-completion endpoints expect a user turn last.
        $lastMessage = end($messages);
        if ($lastMessage && $lastMessage['role'] !== 'user') {
            $messages[] = [
                'role' => 'user',
                'content' => 'Please continue.'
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

    private function calcualteImageToken(int $width, int $height): int
    {
        if ($width > 2048) {
            // Scale down to fit 2048x2048
            $width = 2048;
            $height = (int) (2048 / $width * $height);
        }

        if ($height > 2048) {
            // Scale down to fit 2048x2048
            $height = 2048;
            $width = (int) (2048 / $height * $width);
        }

        if ($width <= $height && $width > 768) {
            $width = 768;
            $height = (int) (768 / $width * $height);
        }

        // Calculate how many 512x512 tiles are needed to cover the image
        $tiles = (int) (ceil($width / 512) + ceil($height / 512));
        return 170 * $tiles + 85;
    }

    private function appendReasoningToken(
        mixed $value,
        string &$reasoningContent
    ): ?string {
        if (!is_scalar($value)) {
            return null;
        }

        $token = (string) $value;
        if ($token === '') {
            return null;
        }

        $reasoningContent .= $token;
        return $token;
    }

    private function appendReasoningDetails(
        mixed $details,
        array &$reasoningDetails
    ): void {
        if (is_array($details)) {
            foreach ($details as $detail) {
                $reasoningDetails[] = $detail;
            }

            return;
        }

        if ($details !== null) {
            $reasoningDetails[] = $details;
        }
    }

    private function resolveReasoningEffort(mixed $reasoning): string
    {
        if ($reasoning === null || $reasoning === false || $reasoning === 'none') {
            return 'none';
        }

        if (is_string($reasoning) && in_array($reasoning, self::REASONING_EFFORTS, true)) {
            return $reasoning;
        }

        return 'low';
    }

    private function collectToolCallsFromChoice(object $choice, array &$calls): void
    {
        foreach (
            [
            $choice->delta->tool_calls ?? null,
            $choice->message->tool_calls ?? null,
            $choice->tool_calls ?? null,
            ] as $toolCalls
        ) {
            if (!is_iterable($toolCalls)) {
                continue;
            }

            foreach ($toolCalls as $i => $call) {
                if (!is_object($call)) {
                    continue;
                }

                $index = $call->index ?? $i;
                $this->mergeToolCall($calls, $call, $index);
            }
        }

        foreach (
            [
            $choice->delta->function_call ?? null,
            $choice->message->function_call ?? null,
            ] as $functionCall
        ) {
            if (!is_object($functionCall)) {
                continue;
            }

            $this->mergeToolCall(
                $calls,
                (object) [
                    'id' => $functionCall->id ?? 'call_legacy_function',
                    'type' => 'function',
                    'function' => $functionCall,
                ],
                0
            );
        }
    }

    private function mergeToolCall(
        array &$calls,
        object $call,
        int|string $index
    ): void {
        if (!isset($calls[$index])) {
            $calls[$index] = (object) [
                'id' => null,
                'type' => 'function',
                'function' => (object) [
                    'name' => null,
                    'arguments' => '',
                ],
            ];
        }

        if (isset($call->id)) {
            $calls[$index]->id = $call->id;
        }

        if (isset($call->type)) {
            $calls[$index]->type = $call->type;
        }

        if (!isset($calls[$index]->function)) {
            $calls[$index]->function = (object) [
                'name' => null,
                'arguments' => '',
            ];
        }

        if (!isset($call->function)) {
            return;
        }

        if (isset($call->function->name)) {
            $calls[$index]->function->name = $call->function->name;
        }

        if (isset($call->function->arguments)) {
            $calls[$index]->function->arguments .= $call->function->arguments;
        }
    }

    /**
     * @param array<int,\stdClass> $calls
     * @return list<\stdClass>
     */
    private function normalizeToolCalls(array $calls): array
    {
        ksort($calls);

        $normalized = [];
        foreach ($calls as $index => $call) {
            if (
                !isset($call->function->name)
                || $call->function->name === ''
            ) {
                continue;
            }

            if (!isset($call->id) || $call->id === '') {
                $safeName = preg_replace(
                    '/[^a-zA-Z0-9_-]+/',
                    '_',
                    (string) $call->function->name
                ) ?: 'tool';

                $call->id = sprintf('call_%s_%s', $safeName, (string) $index);
            }

            $normalized[] = $call;
        }

        return $normalized;
    }

    /**
     * Deepseek reasoning models can emit tool calls as DSML inside the reasoning
     * stream instead of OpenAI-compatible delta.tool_calls chunks.
     *
     * @return array<int,object>
     */
    private function extractDsmlToolCalls(string $content): array
    {
        if (!str_contains($content, '<｜DSML｜tool_calls>')) {
            return [];
        }

        if (
            !preg_match_all(
                '/<｜DSML｜invoke\s+name="([^"]+)"[^>]*>(.*?)<\/｜DSML｜invoke>/su',
                $content,
                $matches,
                PREG_SET_ORDER
            )
        ) {
            return [];
        }

        $calls = [];
        foreach ($matches as $index => $match) {
            $name = trim($match[1]);
            if ($name === '') {
                continue;
            }

            $params = [];
            if (
                preg_match_all(
                    '/<｜DSML｜parameter\s+name="([^"]+)"[^>]*>(.*?)<\/｜DSML｜parameter>/su',
                    $match[2],
                    $paramMatches,
                    PREG_SET_ORDER
                )
            ) {
                foreach ($paramMatches as $paramMatch) {
                    $paramName = trim($paramMatch[1]);
                    if ($paramName === '') {
                        continue;
                    }

                    $params[$paramName] = html_entity_decode(
                        trim($paramMatch[2]),
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8'
                    );
                }
            }

            $calls[] = (object) [
                'id' => sprintf('call_%s_dsml_%s', preg_replace('/[^a-zA-Z0-9_-]+/', '_', $name) ?: 'tool', $index),
                'type' => 'function',
                'function' => (object) [
                    'name' => $name,
                    'arguments' => json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ],
            ];
        }

        return $calls;
    }

    private function createAssistantToolMessage(
        array $calls,
        string $reasoningContent,
        array $reasoningDetails,
        string $written = ''
    ): array {
        $message = [
            'role' => 'assistant',
            // What it already told the person: without it, the next round told it all again (audit 22/12).
            'content' => trim($written) !== '' ? $written : null,
            'tool_calls' => $calls,
        ];

        if ($reasoningContent !== '') {
            $message['reasoning_content'] = $reasoningContent;
        }

        if ($reasoningDetails) {
            $message['reasoning_details'] = $reasoningDetails;
        }

        return $message;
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

    private function isFusionRequest(?array $config): bool
    {
        return ($config['config']['openrouter_model'] ?? null) === 'openrouter/fusion';
    }

    private function shouldRetryStream(
        ApiException|NetworkExceptionInterface $exception,
        bool $receivedData,
        int $attempts
    ): bool {
        if ($receivedData || $attempts >= 2) {
            return false;
        }

        // Nothing reached the user yet, so a dropped connection (OpenRouter's
        // HTTP/2 PROTOCOL_ERROR resets) is safe to send again.
        if ($exception instanceof NetworkExceptionInterface) {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'provider returned error')
            || str_contains($message, 'upstream connect error')
            || str_contains($message, 'connection termination')
            || str_contains($message, 'temporarily rate-limited')
            || str_contains($message, 'rate-limited upstream')
            || str_contains($message, ' 429')
            || str_contains($message, '429 ');
    }

    private function extractResponseContent(object $data): string
    {
        $choice = $data->choices[0] ?? null;
        if (!is_object($choice)) {
            return '';
        }

        return $this->extractChoiceContent($choice) ?? '';
    }

    private function extractChoiceContent(object $choice): ?string
    {
        if (
            property_exists($choice, 'delta')
            && is_object($choice->delta)
            && property_exists($choice->delta, 'content')
        ) {
            return $this->contentToText($choice->delta->content);
        }

        if (
            property_exists($choice, 'message')
            && is_object($choice->message)
            && property_exists($choice->message, 'content')
        ) {
            return $this->contentToText($choice->message->content);
        }

        if (property_exists($choice, 'text')) {
            return $this->contentToText($choice->text);
        }

        return null;
    }

    private function contentToText(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (is_scalar($content)) {
            return (string) $content;
        }

        if (!is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
                continue;
            }

            if (is_array($part)) {
                $parts[] = $this->contentToText($part['text'] ?? $part['content'] ?? '');
                continue;
            }

            if (is_object($part)) {
                $parts[] = $this->contentToText($part->text ?? $part->content ?? '');
            }
        }

        return implode('', $parts);
    }
}
