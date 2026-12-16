<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Gioni06\Gpt3Tokenizer\Gpt3Tokenizer;

/**
 * Estimates prompt token counts across text, quotes, tool calls, tool results
 * (after micro-compaction), and images.
 *
 * Uses Gpt3Tokenizer when provided for short/medium strings to keep small
 * budget boundaries exact, and falls back to a fast conservative UTF-8 ratio
 * on very large blobs so token estimation never stalls PHP-FPM.
 */
final class TokenEstimator
{
    /** Above this byte length, fast ratio avoids slow BPE encoding on huge tool JSONs. */
    private const FAST_ESTIMATE_THRESHOLD = 24000;
    private const CHARS_PER_TOKEN = 3.5;
    private const IMAGE_TOKEN_ESTIMATE = 765;
    private const MESSAGE_OVERHEAD_TOKENS = 6;

    public function __construct(
        private ?Gpt3Tokenizer $tokenizer = null,
    ) {
    }

    public function estimateText(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        if ($this->tokenizer !== null && strlen($text) <= self::FAST_ESTIMATE_THRESHOLD) {
            return $this->tokenizer->count($text);
        }

        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }

    /**
     * @param iterable<string> $strings
     */
    public function estimateStrings(iterable $strings): int
    {
        $total = 0;
        foreach ($strings as $text) {
            $total += $this->estimateText($text);
        }

        return $total;
    }

    public function estimateMessage(
        MessageEntity $message,
        ?ToolOutputMicroCompactor $compactor = null,
        int $distanceFromLeaf = 0,
        bool $countImages = true,
    ): int {
        $tokens = self::MESSAGE_OVERHEAD_TOKENS;

        $text = $message->getModelText();
        if ($text !== null && $text !== '') {
            $tokens += $this->estimateText($text);
        }

        $quote = $message->getQuote()->value;
        if ($quote !== null && $quote !== '') {
            $tokens += $this->estimateText($quote) + 8;
        }

        foreach ($message->getParts()->all() as $part) {
            if (!$part instanceof ToolPart || $part->result === null) {
                continue;
            }

            $encodedParams = json_encode($part->params, JSON_UNESCAPED_UNICODE);
            $tokens += $this->estimateText($part->name);
            if (
                is_string($encodedParams)
                && $encodedParams !== ''
                && $encodedParams !== '[]'
                && $encodedParams !== '{}'
            ) {
                $tokens += $this->estimateText($encodedParams);
            }

            $projectedResult = $compactor !== null
                ? ($compactor->projectResult($part, $distanceFromLeaf) ?? '')
                : $part->result;
            $tokens += $this->estimateText($projectedResult) + 12;
        }

        if ($countImages && $message->getRole()->value === 'user') {
            $images = $message->getImages();
            if ($images !== []) {
                $tokens += count($images) * self::IMAGE_TOKEN_ESTIMATE;
            }
        }

        return $tokens;
    }
}
