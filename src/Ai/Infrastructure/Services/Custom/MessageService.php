<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Quote;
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
use File\Infrastructure\FileService;
use Generator;
use Easy\Container\Attributes\Inject;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;

class MessageService extends AbstractBaseService implements
    MessageServiceInterface
{
    private const REASONING_EFFORTS = [
        'minimal',
        'low',
        'medium',
        'high',
        'xhigh',
        'max',
    ];

    public function __construct(
        private Client $client,
        private Gpt3Tokenizer $tokenizer,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        private Helper $helper,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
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

    #[Override]
    public function generateMessage(
        Model $model,
        MessageEntity $message,
        ?array $params = null,
    ): Generator {
        $inputTokensCount = 0;
        $outputTokensCount = 0;
        $toolCost = new CreditCount(0);
        $messages = $this->buildMessageHistory(
            $message,
            128000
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

            if ($mode !== 'intrinsic') {
                $body['reasoning_effort'] = $this->resolveReasoningEffort(
                    $params['reasoning'] ?? null
                );
            }
        }

        if ($config && ($config['capabilities']['function_calling'] ?? false)) {
            $tools = $this->getTools($message);
            if ($tools) {
                $body['tools'] = $tools;
                $body['tool_choice'] = 'auto';
            }
        }

        if ($this->isFusionRequest($config)) {
            $body['stream'] = false;
            unset($body['stream_options']);

            $resp = $this->client->sendRequest($model, 'POST', '/chat/completions', $body);
            $data = json_decode(
                $resp->getBody()->getContents(),
                flags: JSON_THROW_ON_ERROR
            );

            $usage = $this->helper->findUsageObject($data);
            if ($usage) {
                $inputTokensCount += $usage->prompt_tokens ?? 0;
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
        while ($continue) {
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
                            $inputTokensCount += $usage->prompt_tokens ?? 0;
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
                } catch (ApiException $th) {
                    if ($this->shouldRetryStream($th, $receivedData, $streamAttempts)) {
                        $streamAttempts++;
                        usleep(250000 * $streamAttempts);
                        continue;
                    }

                    throw $th;
                }
            }

            $calls = $this->normalizeToolCalls($calls);
            if (!$calls && $reasoningContent !== '') {
                $calls = $this->extractDsmlToolCalls($reasoningContent);
                if ($calls) {
                    $reasoningContent = '';
                    $reasoningDetails = [];
                }
            }

            if ($calls) {
                // $body['messages'] = []; // Clear messages
                $body['messages'][] = $this->createAssistantToolMessage(
                    $calls,
                    $reasoningContent,
                    $reasoningDetails
                );
            }

            if ($calls && ++$toolRounds > max(1, min(20, $this->maxToolRounds))) {
                throw new \RuntimeException('Maximum tool execution rounds exceeded.');
            }

            $continue = false;
            foreach ($calls as $call) {
                $callId = (string) ($call->id ?? uniqid('call_', true));
                $arguments = json_decode($call->function->arguments ?? '{}', true) ?? [];
                yield new ToolCallPart($callId, $call->function->name, $arguments);

                $tool = $this->tools->find($call->function->name);
                if (!$tool) {
                    $content = 'The requested tool is not available.';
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
                    $cr = $tool->call(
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

                    $content = $cr->content;
                } catch (CallException $th) {
                    $handledInUi = $th->isHandledInUi();

                    $content = $th->getMessage();
                }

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
                    break;
                }

                $continue = true;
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

        return new CreditCount(
            (float) ($inputCost->value ?? 0)
            + (float) ($outputCost->value ?? 0)
            + (float) ($toolCost->value ?? 0)
        );
    }

    private function buildMessageHistory(
        MessageEntity $message,
        int $maxContextTokens,
        int $maxMessages = 20,
        int $maxImages = 2
    ): array {
        $messages = [];
        $current = $message;
        $inputTokensCount = 0;

        $imageCount = 0;
        while (true) {
            $plain = $current->getText();
            if ($plain) {
                if ($current->getQuote()->value) {
                    array_unshift(
                        $messages,
                        $this->generateQuoteMessage($current->getQuote())
                    );
                }

                $tokens = 0;

                if ($current->getRole()->value == 'assistant') {
                    $content = $plain;
                } else {
                    $content = [];

                    if ($current->getRole()->value == 'user') {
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
                                $tokens += $this->calcualteImageToken(
                                    $img->getWidth()->value,
                                    $img->getHeight()->value
                                );
                            } catch (Throwable $th) {
                                // Unable to load image
                            }
                        }
                    }

                    $content[] = [
                        'type' => 'text',
                        'text' => $plain
                    ];
                }


                $tokens += $this->tokenizer->count($plain);

                if ($tokens + $inputTokensCount > $maxContextTokens) {
                    break;
                }

                $inputTokensCount += $tokens;

                array_unshift($messages, [
                    'role' => $current->getRole()->value,
                    'content' => $content
                ]);
            }

            if (count($messages) >= $maxMessages) {
                break;
            }

            if ($current->getParent()) {
                $current = $current->getParent();
                continue;
            }

            break;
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
        foreach ($this->tools->getSystemInstructionsForMessage($message) as $instructions) {
            $messages[] = [
                'role' => 'system',
                'content' => $instructions
            ];
        }

        // Combine all system messages
        $systemMessages = [];
        $nonSystemMessages = [];

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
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

        // Process non-system messages with alternating roles
        $lastRole = null;
        foreach ($nonSystemMessages as $msg) {
            // Tool messages don't break the alternating pattern
            if ($msg['role'] === 'tool') {
                $finalMessages[] = $msg;
                continue;
            }

            if ($lastRole === $msg['role'] && $lastRole !== 'tool') {
                // If we have consecutive messages of the same role,
                // insert an intermediary message
                if ($msg['role'] === 'user') {
                    $finalMessages[] = [
                        'role' => 'assistant',
                        'content' => 'Please continue.'
                    ];
                } else {
                    $finalMessages[] = [
                        'role' => 'user',
                        'content' => 'Please continue.'
                    ];
                }
            }

            $finalMessages[] = $msg;
            $lastRole = $msg['role'];
        }

        // Ensure the last message is from the user
        $lastMessage = end($finalMessages);
        if ($lastMessage && $lastMessage['role'] !== 'user') {
            $finalMessages[] = [
                'role' => 'user',
                'content' => 'Please continue.'
            ];
        }

        return $finalMessages;
    }

    private function generateQuoteMessage(Quote $quote): array
    {
        return [
            'role' => 'system',
            'content' => 'The user is referring to this in particular:\n' . $quote->value
        ];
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
        array $reasoningDetails
    ): array {
        $message = [
            'role' => 'assistant',
            'content' => null,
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

    private function getTools(MessageEntity $message): array
    {
        $tools = [];

        foreach ($this->tools->getToolsForMessage($message) as $key => $tool) {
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
        ApiException $exception,
        bool $receivedData,
        int $attempts
    ): bool {
        if ($receivedData || $attempts >= 2) {
            return false;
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
