<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Ollama;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolResponseStream;
use Billing\Domain\ValueObjects\CreditCount;
use File\Infrastructure\FileService;
use Generator;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Override;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Traversable;

class MessageService implements MessageServiceInterface
{
    /** @var string[] */
    private array $models = [];
    private array $modelConfigs = [];

    public function __construct(
        private Client $client,
        private Gpt3Tokenizer $tokenizer,
        private CostCalculator $calc,
        private FileService $fs,
        private ToolCollection $tools,
        private ModelRegistry $registry,
    ) {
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
        $inputTokensCount = 0;
        $outputTokensCount = 0;
        $toolCost = new CreditCount(0);
        $messages = $this->buildMessageHistory(
            $message,
            128000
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
            $tools = $this->getTools($message);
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

        foreach ($calls as $call) {
            $arguments = (array) $call->function->arguments;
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
                $body['messages'][] = ['role' => 'tool', 'content' => $content];
                $callAgain = true;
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
            $text = $current->getText();
            if ($text) {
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

                $tokens += $this->tokenizer->count($text);

                if ($tokens + $inputTokensCount > $maxContextTokens) {
                    break;
                }

                $inputTokensCount += $tokens;

                $msg = [
                    'role' => $current->getRole()->value,
                    'content' => $text
                ];

                if ($images) {
                    $msg['images'] = $images;
                }

                array_unshift($messages, $msg);

                if ($current->getQuote()->value) {
                    array_unshift(
                        $messages,
                        $this->generateQuoteMessage($current->getQuote())
                    );
                }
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

        if ($messages && end($messages)['role'] === 'system') {
            $messages[] = [
                'role' => 'assistant',
                'content' => ''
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

    private function supportsStreaming(Model $model): bool
    {
        $config = $this->modelConfigs[$model->value] ?? null;

        return (bool) ($config['capabilities']['streaming'] ?? true);
    }
}
