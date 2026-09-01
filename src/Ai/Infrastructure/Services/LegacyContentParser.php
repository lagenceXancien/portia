<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Application\Services\ReasoningSummaryFormatter;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * Parses legacy tagged message content into structured parts.
 *
 * Supports legacy thinking blocks and tool markup in stored message content.
 */
final class LegacyContentParser
{
    public function parse(?Content $content): PartCollection
    {
        return $this->parseRaw($content?->value);
    }

    public function parseRaw(?string $raw): PartCollection
    {
        if ($raw === null || trim($raw) === '') {
            return new PartCollection();
        }

        if (
            strpos($raw, '<think') === false
            && strpos($raw, '<redacted_thinking>') === false
            && strpos($raw, '<tool') === false
        ) {
            return new PartCollection([new TextPart($raw)]);
        }

        $parts = [];
        $pattern = '/<(think|redacted_thinking|tool)'
            . '(?:\s+summary="([^"]*)")?'
            . '(?:\s+name="([^"]*)")?'
            . '(?:\s+params=\'([^\']*)\')?'
            . '(?:\s+summary="([^"]*)")?\s*>'
            . '(.*?)<\/(?:think|redacted_thinking|tool)>/s';
        $offset = 0;

        if (preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $matchStart = $match[0][1];
                $matchLength = strlen($match[0][0]);

                if ($matchStart > $offset) {
                    $textBefore = substr($raw, $offset, $matchStart - $offset);
                    if (trim($textBefore) !== '') {
                        $parts[] = new TextPart($textBefore);
                    }
                }

                $tagType = $match[1][0];
                $innerContent = $match[6][0];

                if ($tagType === 'think' || $tagType === 'redacted_thinking') {
                    $explicitSummary = (!empty($match[2][0]))
                        ? $match[2][0]
                        : ((!empty($match[5][0])) ? $match[5][0] : null);

                    if (trim($innerContent) !== '') {
                        $summary = ReasoningSummaryFormatter::summarize(
                            $explicitSummary ?: $innerContent
                        );
                        $parts[] = new ReasoningPart(
                            [['title' => $summary, 'text' => $innerContent]],
                            $innerContent
                        );
                    }
                } elseif ($tagType === 'tool') {
                    $name = $match[3][0];
                    $paramsJson = $match[4][0];
                    $paramsJson = html_entity_decode($paramsJson, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $params = json_decode($paramsJson, true) ?? [];

                    $parts[] = new ToolPart(
                        uniqid('tool_', true),
                        $name,
                        $params,
                        'result',
                        $innerContent
                    );
                }

                $offset = $matchStart + $matchLength;
            }
        }

        if ($offset < strlen($raw)) {
            $remaining = substr($raw, $offset);
            if (trim($remaining) !== '') {
                $parts[] = new TextPart($remaining);
            }
        }

        return new PartCollection($parts);
    }
}
