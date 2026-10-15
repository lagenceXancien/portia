<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Anthropic;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Quote;
use File\Domain\Entities\ImageFileEntity;
use File\Infrastructure\FileService;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;
use Throwable;

final class MessageHistoryBuilder
{
    public function __construct(
        private FileService $fs,
        private Gpt3Tokenizer $tokenizer,
    ) {
    }

    /**
     * Anthropic messages array.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildMessages(
        MessageEntity $message,
        int $maxContextTokens = 200000,
        int $maxMessages = 20,
        int $maxImages = 2,
    ): array {
        $inputTokensCount = 0;
        $messages = [];
        $current = $message;
        $imageCount = 0;

        while (true) {
            $expanded = $this->expandMessages($current, $imageCount, $maxImages);
            $imageCount = $expanded['imageCount'];

            foreach (array_reverse($expanded['messages']) as $msg) {
                $tokens = $this->countTokens(
                    $this->collectTextFromBlocks(
                        is_array($msg['content']) ? $msg['content'] : []
                    )
                );

                if ($tokens + $inputTokensCount > $maxContextTokens) {
                    break 2;
                }

                $inputTokensCount += $tokens;
                array_unshift($messages, $msg);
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

        // Truncation walks block by block, so it can keep a tool_result turn
        // while dropping the assistant tool_use it answers. The API rejects
        // the stranded result; drop it and anything before it.
        while ($messages && $this->isToolResultOnly($messages[0])) {
            array_shift($messages);
        }

        if ($messages && $messages[0]['role'] !== 'user') {
            array_unshift($messages, [
                'role' => 'user',
                'content' => '-',
            ]);
        }

        return $messages;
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
                        $assistantBlocks[] = [
                            'type' => 'tool_use',
                            'id' => $part->id,
                            'name' => $part->name,
                            'input' => (object) $part->params,
                        ];
                        $toolResults[] = [
                            'type' => 'tool_result',
                            'tool_use_id' => $part->id,
                            'content' => $part->result,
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
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'] ?? '';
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
