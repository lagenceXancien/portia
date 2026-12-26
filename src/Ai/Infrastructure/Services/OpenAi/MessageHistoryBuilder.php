<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Application\Services\Context\WorkingContext;
use Ai\Application\Services\Context\WorkingContextBuilder;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\MessagePartInterface;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use File\Domain\Entities\ImageFileEntity;
use File\Infrastructure\FileService;
use Throwable;

final class MessageHistoryBuilder
{
    private WorkingContextBuilder $workingContext;

    public function __construct(
        private FileService $fs,
        ?WorkingContextBuilder $workingContext = null,
    ) {
        $this->workingContext = $workingContext ?? new WorkingContextBuilder();
    }

    public function buildContext(
        MessageEntity $message,
        ?Model $model = null,
        ?int $maxMessages = null,
        ?int $maxContextChars = null,
        int $reservedSystemTokens = 0,
        bool $countImages = true,
    ): WorkingContext {
        $maxContextTokens = $maxContextChars !== null
            ? max(1, (int) floor($maxContextChars / 3.5))
            : null;

        return $this->workingContext->build(
            $message,
            model: $model,
            maxContextTokens: $maxContextTokens,
            maxMessages: $maxMessages,
            reservedSystemTokens: $reservedSystemTokens,
            countImages: $countImages,
        );
    }

    /**
     * OpenAI Responses API input items.
     *
     * Walks the active branch through WorkingContextBuilder (compaction
     * checkpoint, micro-compacted aged tool outputs, real model token budget),
     * while preserving explicit maxMessages/maxContextChars caps when passed.
     *
     * @param bool $withImages false for a model whose input modalities lack
     *                         "image": inlining one there is a permanent 400.
     * @return array<int, array<string, mixed>>
     */
    public function buildInput(
        MessageEntity $message,
        ?int $maxMessages = null,
        ?int $maxImages = null,
        ?int $maxContextChars = null,
        bool $withImages = true,
        ?Model $model = null,
        ?WorkingContext $context = null,
    ): array {
        $context ??= $this->buildContext(
            $message,
            model: $model,
            maxMessages: $maxMessages,
            maxContextChars: $maxContextChars,
            countImages: $withImages,
        );
        $maxImages ??= $context->images();

        $input = [];
        $chars = 0;
        $charCap = $maxContextChars ?? (int) ($context->budget->effectiveInputBudget * 4);
        $imageBudget = $withImages ? $maxImages : 0;
        $emittedTurns = 0;

        for ($i = count($context->messages) - 1; $i >= 0; $i--) {
            $current = $context->messages[$i];
            $items = $this->expandMessage($current, $imageBudget, $context);
            $chars += $this->charsOf($items);
            if ($emittedTurns > 0 && $chars > $charCap) {
                break;
            }

            foreach (array_reverse($items) as $item) {
                array_unshift($input, $item);
            }

            $emittedTurns++;
        }

        $compactionBlock = $context->formatCompactionBlock();
        if ($compactionBlock !== null) {
            array_unshift($input, $this->textMessage('user', $compactionBlock));
        }

        return $input;
    }

    /** @param array<int, array<string, mixed>> $items */
    private function charsOf(array $items): int
    {
        $chars = 0;
        foreach ($items as $item) {
            foreach ((array) ($item['content'] ?? []) as $block) {
                $chars += strlen((string) (is_array($block) ? ($block['text'] ?? '') : $block));
            }
            $chars += strlen((string) ($item['arguments'] ?? '')) + strlen((string) ($item['output'] ?? ''));
        }

        return $chars;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function expandMessage(
        MessageEntity $message,
        int &$imageBudget,
        ?WorkingContext $context = null,
    ): array {
        $items = [];
        $role = $message->getRole()->value;
        $parts = $message->getParts();
        $imageBlocks = [];

        // The quoted passage rides inside the turn it belongs to. Sent as its
        // own system entry it read as background boilerplate rather than as the
        // text the user is pointing at.
        $quote = $message->getQuote()->value
            ? "\n\nThe user is referring to this in particular:\n"
                . $message->getQuote()->value
            : '';

        if ($role === 'user') {
            // Newest images first: the walk starts at the latest message, so
            // the budget keeps what the user just attached.
            foreach ($message->getImages() as $img) {
                if ($imageBudget <= 0) {
                    break;
                }
                $block = $this->imageBlock($img);
                if ($block) {
                    $imageBlocks[] = $block;
                    $imageBudget--;
                }
            }
        }

        if (!$parts->isEmpty()) {
            if ($role === 'user') {
                $content = $imageBlocks;

                foreach ($parts->all() as $part) {
                    if ($part instanceof TextPart && $part->text !== '') {
                        $content[] = $this->textContent($role, $part->text);
                        continue;
                    }

                    $expanded = $this->expandPart($part, $role, $message, $context);
                    foreach ($expanded as $item) {
                        $items[] = $item;
                    }
                }

                if ($quote !== '') {
                    $content[] = $this->textContent($role, $quote);
                }

                if ($content) {
                    $items[] = $this->contentMessage($role, $content);
                }

                return $items;
            }

            foreach ($parts->all() as $part) {
                $expanded = $this->expandPart($part, $role, $message, $context);
                foreach ($expanded as $item) {
                    $items[] = $item;
                }
            }

            if ($quote !== '') {
                $items[] = $this->textMessage($role, $quote);
            }

            return $items;
        }

        $text = $message->getText();
        if ($text) {
            $text .= $quote;
        }

        if ($text || $imageBlocks) {
            $content = $imageBlocks;
            if ($text) {
                $content[] = $this->textContent($role, $text);
            } elseif ($quote !== '') {
                $content[] = $this->textContent($role, $quote);
            }

            $items[] = $this->contentMessage($role, $content);
        } elseif ($quote !== '') {
            $items[] = $this->textMessage($role, $quote);
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function expandPart(
        MessagePartInterface $part,
        string $role,
        MessageEntity $message,
        ?WorkingContext $context = null,
    ): array {
        if ($part instanceof TextPart && $part->text !== '') {
            return [$this->textMessage($role, $part->text)];
        }

        if ($part instanceof ToolPart) {
            // A call persisted without its result (generation interrupted
            // between the call and the tool's answer) must not be replayed:
            // the Responses API rejects a function_call with no output, which
            // would fail every later turn of this branch.
            if ($part->result !== null) {
                $projectedResult = $context !== null
                    ? ($context->projectToolResult($message, $part) ?? $part->result)
                    : $part->result;

                return [
                    [
                        'type' => 'function_call',
                        'call_id' => $part->id,
                        'name' => $part->name,
                        'arguments' => json_encode($part->params),
                    ],
                    [
                        'type' => 'function_call_output',
                        'status' => 'completed',
                        'output' => $projectedResult,
                        'call_id' => $part->id,
                    ],
                ];
            }
        }

        return [];
    }

    private function textMessage(string $role, string $text): array
    {
        return $this->contentMessage($role, [$this->textContent($role, $text)]);
    }

    /**
     * @param array<int, array<string, mixed>> $content
     */
    private function contentMessage(string $role, array $content): array
    {
        return [
            'role' => $role,
            'type' => 'message',
            'content' => $content,
        ];
    }

    private function textContent(string $role, string $text): array
    {
        return [
            'type' => $role === 'assistant' ? 'output_text' : 'input_text',
            'text' => $text,
        ];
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
                'type' => 'input_image',
                'detail' => 'auto',
                'image_url' => 'data:image/' . $ext
                    . ';base64,' . base64_encode($imgContent),
            ];
        } catch (Throwable) {
            return null;
        }
    }
}
