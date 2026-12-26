<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Anthropic;

use Ai\Application\Services\Context\TokenEstimator;
use Ai\Application\Services\Context\WorkingContext;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Quote;
use File\Domain\Entities\ImageFileEntity;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Throwable;

final class MessageHistoryBuilder
{
    private WorkingContextBuilder $workingContext;

    public function __construct(
        private FileService $fs,
        private Gpt3Tokenizer $tokenizer,
        ?WorkingContextBuilder $workingContext = null,
    ) {
        $this->workingContext = $workingContext ?? new WorkingContextBuilder(
            estimator: new TokenEstimator($this->tokenizer),
        );
    }

    public function buildContext(
        MessageEntity $message,
        ?Model $model = null,
        ?int $maxContextTokens = null,
        ?int $maxMessages = null,
        int $reservedSystemTokens = 0,
    ): WorkingContext {
        return $this->workingContext->build(
            $message,
            model: $model,
            maxContextTokens: $maxContextTokens,
            maxMessages: $maxMessages,
            reservedSystemTokens: $reservedSystemTokens,
        );
    }

    /**
     * Anthropic messages array.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildMessages(
        MessageEntity $message,
        ?int $maxContextTokens = null,
        ?int $maxMessages = null,
        ?int $maxImages = null,
        ?Model $model = null,
        ?WorkingContext $context = null,
    ): array {
        $context ??= $this->buildContext(
            $message,
            model: $model,
            maxContextTokens: $maxContextTokens,
            maxMessages: $maxMessages,
        );
        $maxImages ??= $context->images();

        $tokenLimit = $maxContextTokens ?? $context->budget->effectiveInputBudget;
        $inputTokensCount = 0;
        $messages = [];
        $imageCount = 0;

        // Walk selected messages newest-first so image budget and strict token
        // checks always preserve the most recent turns.
        for ($i = count($context->messages) - 1; $i >= 0; $i--) {
            $current = $context->messages[$i];
            $expanded = $this->expandMessages($current, $imageCount, $maxImages, $context);
            $imageCount = $expanded['imageCount'];

            foreach (array_reverse($expanded['messages']) as $msg) {
                $tokens = $this->countTokens(
                    $this->collectTextFromBlocks(
                        is_array($msg['content']) ? $msg['content'] : []
                    )
                );

                if ($messages !== [] && $tokens + $inputTokensCount > $tokenLimit) {
                    break 2;
                }

                $inputTokensCount += $tokens;
                array_unshift($messages, $msg);
            }
        }

        // Truncation walks block by block, so it can keep a tool_result turn
        // while dropping the assistant tool_use it answers. The API rejects
        // the stranded result; drop it and anything before it.
        while ($messages && $this->isToolResultOnly($messages[0])) {
            array_shift($messages);
        }

        $compactionBlock = $context->formatCompactionBlock();
        if ($compactionBlock !== null) {
            if ($messages && $messages[0]['role'] === 'user') {
                array_unshift($messages, [
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'text',
                        'text' => 'Understood. I have the compacted context of our earlier conversation and will continue from here.',
                    ]],
                ]);
            }

            array_unshift($messages, [
                'role' => 'user',
                'content' => [[
                    'type' => 'text',
                    'text' => $compactionBlock,
                ]],
            ]);
        } elseif ($messages && $messages[0]['role'] !== 'user') {
            array_unshift($messages, [
                'role' => 'user',
                'content' => '-',
            ]);
        }

        return self::mergeConsecutiveSameRole($messages);
    }

    /**
     * Anthropic requires alternating user/assistant turns. Process handoff notes can sit
     * directly after an assistant message without a synthetic user bubble, so adjacent
     * messages with the same role are merged into one turn here.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private static function mergeConsecutiveSameRole(array $messages): array
    {
        $merged = [];
        foreach ($messages as $msg) {
            $role = $msg['role'] ?? null;
            $blocks = is_array($msg['content'] ?? null)
                ? $msg['content']
                : [['type' => 'text', 'text' => (string) ($msg['content'] ?? '')]];

            $prevIndex = count($merged) - 1;
            if ($prevIndex >= 0 && ($merged[$prevIndex]['role'] ?? null) === $role) {
                $prevBlocks = is_array($merged[$prevIndex]['content'] ?? null)
                    ? $merged[$prevIndex]['content']
                    : [['type' => 'text', 'text' => (string) ($merged[$prevIndex]['content'] ?? '')]];
                $merged[$prevIndex]['content'] = array_merge($prevBlocks, $blocks);
                continue;
            }

            $merged[] = [
                'role' => $role,
                'content' => $blocks,
            ];
        }

        return $merged;
    }

    /** @param array<string, mixed> $message */
    private function isToolResultOnly(array $message): bool
    {
        if (($message['role'] ?? null) !== 'user' || !is_array($message['content'])) {
            return false;
        }

        foreach ($message['content'] as $block) {
            if (($block['type'] ?? null) !== 'tool_result') {
                return false;
            }
        }

        return $message['content'] !== [];
    }

    /**
     * @return array{messages: array<int, array<string, mixed>>, imageCount: int}
     */
    private function expandMessages(
        MessageEntity $message,
        int $imageCount,
        int $maxImages,
        ?WorkingContext $context = null,
    ): array {
        $role = $message->getRole()->value;
        $parts = $message->getParts();
        $imageBlocks = [];

        if ($role === 'user') {
            foreach ($message->getImages() as $img) {
                if ($imageCount >= $maxImages) {
                    break;
                }

                $block = $this->imageBlock($img);
                if ($block) {
                    $imageBlocks[] = $block;
                    $imageCount++;
                }
            }
        }

        if (!$parts->isEmpty()) {
            $assistantBlocks = [];
            $toolResults = [];
            $userBlocks = [];
            $messages = [];

            foreach ($parts->all() as $part) {
                if ($part instanceof TextPart && $part->text !== '') {
                    if ($role === 'assistant') {
                        // Du texte écrit après un résultat d'outil vient après ce
                        // résultat : sinon le modèle relit sa réponse finale avant
                        // l'appel qui l'a produite (vu avec call_agent, 22/09).
                        if ($toolResults !== []) {
                            $messages[] = ['role' => 'assistant', 'content' => $assistantBlocks];
                            $messages[] = ['role' => 'user', 'content' => $toolResults];
                            $assistantBlocks = [];
                            $toolResults = [];
                        }
                        $assistantBlocks[] = ['type' => 'text', 'text' => $part->text];
                    } else {
                        $userBlocks[] = ['type' => 'text', 'text' => $part->text];
                    }
                } elseif ($part instanceof ToolPart) {
                    // Skip a call persisted without its result: a tool_use
                    // with no matching tool_result is rejected by the API
                    // and would fail every later turn of this branch.
                    if ($part->result !== null) {
                        $projectedResult = $context !== null
                            ? ($context->projectToolResult($message, $part) ?? $part->result)
                            : $part->result;
                        $assistantBlocks[] = [
                            'type' => 'tool_use',
                            'id' => $part->id,
                            'name' => $part->name,
                            'input' => (object) $part->params,
                        ];
                        $toolResults[] = [
                            'type' => 'tool_result',
                            'tool_use_id' => $part->id,
                            'content' => $projectedResult,
                        ];
                    }
                }
            }

            if ($role === 'assistant' && !empty($assistantBlocks)) {
                $messages[] = ['role' => 'assistant', 'content' => $assistantBlocks];
            }

            if (!empty($toolResults)) {
                $messages[] = ['role' => 'user', 'content' => $toolResults];
            }

            // Every message written since the parts migration has parts, so
            // without this the quote — the passage the user is pointing at,
            // including Canvas comments — was dropped from the history on this
            // provider and the model answered as if nothing had been
            // referenced. It counts as content in its own right: a message may
            // carry nothing but comments.
            if ($role === 'user' && $message->getQuote()->value) {
                $userBlocks[] = [
                    'type' => 'text',
                    'text' => $this->quoteText($message->getQuote()),
                ];
            }

            if ($role === 'user' && (!empty($userBlocks) || !empty($imageBlocks))) {
                $messages[] = [
                    'role' => 'user',
                    'content' => array_merge($imageBlocks, $userBlocks),
                ];
            }

            return ['messages' => $messages, 'imageCount' => $imageCount];
        }

        $text = $message->getText();
        $quote = $message->getQuote()->value;

        if (!$text && !$quote && empty($imageBlocks)) {
            return ['messages' => [], 'imageCount' => $imageCount];
        }

        if ($quote) {
            $text = $text
                ? $text . "\n\n" . $this->quoteText($message->getQuote())
                : $this->quoteText($message->getQuote());
        }

        return [
            'messages' => [[
                'role' => $role,
                'content' => array_merge(
                    $imageBlocks,
                    [['type' => 'text', 'text' => $text ?? '']]
                ),
            ]],
            'imageCount' => $imageCount,
        ];
    }

    private function quoteText(Quote $quote): string
    {
        return "The user is referring to this in particular:\n" . $quote->value;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private function collectTextFromBlocks(array $blocks): string
    {
        $text = '';
        foreach ($blocks as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'text') {
                $text .= (string) ($block['text'] ?? '');
            } elseif ($type === 'tool_use') {
                $text .= (string) ($block['name'] ?? '');
                $encoded = json_encode($block['input'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) {
                    $text .= $encoded;
                }
            } elseif ($type === 'tool_result') {
                $content = $block['content'] ?? '';
                if (is_string($content)) {
                    $text .= $content;
                } elseif (is_array($content)) {
                    $encoded = json_encode($content, JSON_UNESCAPED_UNICODE);
                    if (is_string($encoded)) {
                        $text .= $encoded;
                    }
                }
            }
        }

        return $text;
    }

    private function imageBlock(ImageFileEntity $img): ?array
    {
        try {
            $imgContent = $this->fs->getFileContents($img);
            $ext = $img->getExtension();
            if ($ext === 'jpg') {
                $ext = 'jpeg';
            }

            return [
                'type' => 'image',
                'source' => [
                    'type' => 'base64',
                    'media_type' => 'image/' . $ext,
                    'data' => base64_encode($imgContent),
                ],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function countTokens(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        return $this->tokenizer->count($text);
    }
}
