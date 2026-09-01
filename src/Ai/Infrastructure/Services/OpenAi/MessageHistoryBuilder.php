<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\MessagePartInterface;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Quote;
use File\Domain\Entities\ImageFileEntity;
use File\Infrastructure\FileService;
use Throwable;

final class MessageHistoryBuilder
{
    public function __construct(
        private FileService $fs,
    ) {}

    /**
     * OpenAI Responses API input items.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildInput(MessageEntity $message): array
    {
        $input = [];
        $current = $message;

        while (true) {
            $items = $this->expandMessage($current);
            foreach (array_reverse($items) as $item) {
                array_unshift($input, $item);
            }

            if ($current->getParent()) {
                $current = $current->getParent();
                continue;
            }

            break;
        }

        return $input;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function expandMessage(MessageEntity $message): array
    {
        $items = [];
        $role = $message->getRole()->value;
        $parts = $message->getParts();
        $imageBlocks = [];

        if ($message->getQuote()->value) {
            $items[] = $this->quoteMessage($message->getQuote());
        }

        if ($role === 'user') {
            foreach ($message->getImages() as $img) {
                $block = $this->imageBlock($img);
                if ($block) {
                    $imageBlocks[] = $block;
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

                    $expanded = $this->expandPart($part, $role);
                    foreach ($expanded as $item) {
                        $items[] = $item;
                    }
                }

                if ($content) {
                    $items[] = $this->contentMessage($role, $content);
                }

                return $items;
            }

            foreach ($parts->all() as $part) {
                $expanded = $this->expandPart($part, $role);
                foreach ($expanded as $item) {
                    $items[] = $item;
                }
            }

            return $items;
        }

        $text = $message->getText();
        if ($text || $imageBlocks) {
            $content = $imageBlocks;
            if ($text) {
                $content[] = $this->textContent($role, $text);
            }

            $items[] = $this->contentMessage($role, $content);
        }

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function expandPart(MessagePartInterface $part, string $role): array
    {
        if ($part instanceof TextPart && $part->text !== '') {
            return [$this->textMessage($role, $part->text)];
        }

        if ($part instanceof ToolPart) {
            if ($part->state === 'call' && $part->result === null) {
                return [[
                    'type' => 'function_call',
                    'call_id' => $part->id,
                    'name' => $part->name,
                    'arguments' => json_encode($part->params),
                ]];
            }

            if ($part->result !== null) {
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
                        'output' => $part->result,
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

    private function quoteMessage(Quote $quote): array
    {
        return [
            'role' => 'system',
            'content' => 'The user is referring to this in particular:\n' . $quote->value,
            'type' => 'message',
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
