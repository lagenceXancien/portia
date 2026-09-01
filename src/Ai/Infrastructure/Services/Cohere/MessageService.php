<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Cohere;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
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
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;

class MessageService extends AbstractBaseService implements MessageServiceInterface
{
    private array $aliases = [
        'command-r' => 'command-r-08-2024',
        'command-r-plus' => 'command-r-plus-08-2024'
    ];

    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        private int $maxToolRounds = 8,
    ) {
        parent::__construct($registry, 'cohere', 'llm');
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

        $messages = $this->buildMessageHistory($message);

        $body = [
            'stream' => $this->supportsStreaming($model),
            'model' => $this->aliases[$model->value] ?? $model->value,
            'messages' => $messages,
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
            'command-a-reasoning-08-2025',
            'command-a-03-2025',
            'command-r-plus',
            'command-r',
            'command-r7b-12-2024',
        ];

        if (in_array($model->value, $supported)) {
            $tools = $this->getTools($message);

            if ($tools) {
                $body['tools'] = $tools;
            }
        }

        $toolRounds = 0;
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

            if (!$calls) {
                break;
            }

            if (++$toolRounds > max(1, min(20, $this->maxToolRounds))) {
                throw new \RuntimeException('Maximum tool execution rounds exceeded.');
            }

            $body['messages'][] = [
                'role' => 'assistant',
                'content' => $content,
                'tool_calls' => $calls
            ];

            $stopAfterToolCall = false;
            foreach ($calls as $call) {
                $arguments = json_decode($call->function->arguments, true) ?? [];
                $callId = $call->id ?? uniqid('call_', true);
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
                        'tool_call_id' => $callId,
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

                    $content = $cr->content;
                } catch (CallException $th) {
                    $handledInUi = $th->isHandledInUi();
                    $content = $th->getMessage();
                }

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
    }

    private function buildMessageHistory(
        MessageEntity $message,
        int $maxMessages = 20,
        int $maxImages = 2
    ): array {
        $model = $message->getModel();
        $messages = [];
        $current = $message;
        $imageModels = [
            'command-a-vision-07-2025',
            'c4ai-aya-vision-32b',
            'c4ai-aya-expanse-32b',
        ];

        $imageCount = 0;
        while (true) {
            $text = $current->getText();
            if ($text) {
                if ($current->getQuote()->value) {
                    array_unshift(
                        $messages,
                        $this->generateQuoteMessage($current->getQuote())
                    );
                }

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

        return $messages;
    }

    private function generateQuoteMessage(Quote $quote): array
    {
        return [
            'role' => 'system',
            'content' => 'The user is referring to this in particular:\n' . $quote->value
        ];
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
}
