<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * Projection-only micro-compaction of aged tool outputs.
 *
 * Never mutates persisted MessageEntity rows: it only replaces oversized
 * ToolPart::$result payloads from older turns with a deterministic, cache-stable
 * stub when building the LLM working context.
 */
final class ToolOutputMicroCompactor
{
    /** Number of newest branch messages whose tool outputs remain verbatim. */
    public const DEFAULT_RECENT_TURNS = 4;

    /** Maximum length kept verbatim for aged tool outputs. */
    public const MAX_AGED_RESULT_CHARS = 1500;

    private const WORKSPACE_KNOWLEDGE_TOOL = 'search_workspace_knowledge';

    /**
     * Tools whose results are short user/orchestration contracts that must
     * remain intact across turns.
     *
     * @var list<string>
     */
    private const PRESERVED_TOOLS = [
        'ask_questions',
        'pick_voice',
        'call_agent',
        'schedule_agent',
    ];

    /**
     * Candidate parameter keys used to build a concise, readable stub hint.
     *
     * @var list<string>
     */
    private const HINT_PARAM_KEYS = [
        'query',
        'url',
        'path',
        'title',
        'name',
        'id',
        'document_id',
        'artifact_id',
        'agent_id',
    ];

    public function __construct(
        private int $recentTurns = self::DEFAULT_RECENT_TURNS,
        private int $maxAgedResultChars = self::MAX_AGED_RESULT_CHARS,
    ) {
    }

    /**
     * @param int $distanceFromLeaf 0 = current/leaf message, 1 = its parent, ...
     */
    public function projectResult(ToolPart $part, int $distanceFromLeaf): ?string
    {
        if ($part->result === null) {
            return null;
        }

        if ($distanceFromLeaf < $this->recentTurns) {
            return $part->result;
        }

        if ($part->name === self::WORKSPACE_KNOWLEDGE_TOOL) {
            return '[Workspace knowledge search completed in an earlier turn — '
                . 'verified citations remain in the assistant answer.]';
        }

        if (in_array($part->name, self::PRESERVED_TOOLS, true)) {
            return $part->result;
        }

        $length = mb_strlen($part->result);
        if ($length <= $this->maxAgedResultChars) {
            return $part->result;
        }

        $hint = $this->paramHint($part->params);

        return sprintf(
            '[Tool output compacted: %s%s — %d chars omitted from earlier turn. '
            . 'Re-run tool if full details are needed.]',
            $part->name,
            $hint !== '' ? '(' . $hint . ')' : '',
            $length,
        );
    }

    public function wasCompacted(ToolPart $part, int $distanceFromLeaf): bool
    {
        if ($part->result === null) {
            return false;
        }

        return $this->projectResult($part, $distanceFromLeaf) !== $part->result;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function paramHint(array $params): string
    {
        foreach (self::HINT_PARAM_KEYS as $key) {
            $value = $params[$key] ?? null;
            if (!is_scalar($value)) {
                continue;
            }

            $clean = trim((string) preg_replace('/\s+/', ' ', (string) $value));
            if ($clean === '') {
                continue;
            }

            if (mb_strlen($clean) > 80) {
                $clean = mb_substr($clean, 0, 77) . '...';
            }

            return $key . '=' . $clean;
        }

        return '';
    }
}
