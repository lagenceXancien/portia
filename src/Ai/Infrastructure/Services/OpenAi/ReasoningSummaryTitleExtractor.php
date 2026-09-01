<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Generator;

/**
 * Extracts reasoning section titles from OpenAI Responses API summary text.
 *
 * Titles are embedded at the start of each section as markdown bold:
 * **Title**\n\n
 */
final class ReasoningSummaryTitleExtractor
{
    private const BUFFER_LIMIT = 500;
    private const TITLE_PATTERN = '/^\*\*(.+?)\*\*\n\n/s';

    private int $sectionIndex = 0;
    private ?string $buffer = null;
    private bool $sectionStarted = false;

    public function reset(): void
    {
        $this->sectionIndex = 0;
        $this->buffer = null;
        $this->sectionStarted = false;
    }

    public function onSummaryPartAdded(): void
    {
        $this->buffer = '';
        $this->sectionStarted = false;
    }

    /**
     * @return Generator<int, ReasoningSectionStartPart|ReasoningDeltaPart>
     */
    public function onSummaryTextDelta(string $delta): Generator
    {
        if ($this->sectionStarted) {
            yield new ReasoningDeltaPart($delta, max(0, $this->sectionIndex - 1));

            return;
        }

        $this->buffer .= $delta;

        if (preg_match(self::TITLE_PATTERN, $this->buffer, $matches)) {
            yield from $this->emitSection(trim($matches[1]), substr($this->buffer, strlen($matches[0])));

            return;
        }

        if ($this->shouldFlushWithoutTitle($this->buffer)) {
            yield from $this->emitSection(null, $this->buffer);
        }
    }

    /**
     * @return Generator<int, ReasoningSectionStartPart|ReasoningDeltaPart>
     */
    private function emitSection(?string $title, string $remainder): Generator
    {
        $index = $this->sectionIndex;
        $this->sectionIndex++;
        $this->sectionStarted = true;
        $this->buffer = null;

        yield new ReasoningSectionStartPart($index, $title);

        if ($remainder !== '') {
            yield new ReasoningDeltaPart($remainder, $index);
        }
    }

    private function shouldFlushWithoutTitle(string $buffer): bool
    {
        if ($buffer === '') {
            return false;
        }

        if (strlen($buffer) >= self::BUFFER_LIMIT) {
            return true;
        }

        if (!str_starts_with($buffer, '**')) {
            return true;
        }

        $close = strpos($buffer, '**', 2);
        if ($close === false) {
            return strlen($buffer) > 200;
        }

        $after = substr($buffer, $close + 2);
        if ($after === '') {
            return false;
        }

        if (!str_starts_with($after, "\n")) {
            return true;
        }

        if (str_starts_with($after, "\n\n")) {
            return false;
        }

        return strlen($after) > 1 && $after[1] !== "\n";
    }
}
