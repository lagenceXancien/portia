<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Context\ToolOutputMicroCompactor;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use PHPUnit\Framework\TestCase;

final class ToolOutputMicroCompactorTest extends TestCase
{
    public function testRecentTurnsRemainVerbatim(): void
    {
        $compactor = new ToolOutputMicroCompactor(recentTurns: 4, maxAgedResultChars: 1500);
        $big = str_repeat('x', 5000);
        $part = new ToolPart('call_1', 'web_read', ['url' => 'https://example.test'], 'result', $big);

        self::assertSame($big, $compactor->projectResult($part, 0));
        self::assertSame($big, $compactor->projectResult($part, 3));
        self::assertFalse($compactor->wasCompacted($part, 3));
    }

    public function testAgedOversizedToolOutputIsReplacedByDeterministicStub(): void
    {
        $compactor = new ToolOutputMicroCompactor(recentTurns: 4, maxAgedResultChars: 1500);
        $big = str_repeat('x', 4200);
        $part = new ToolPart('call_1', 'web_search', ['query' => 'Avatawork pricing'], 'result', $big);

        $projected = $compactor->projectResult($part, 4);

        self::assertTrue($compactor->wasCompacted($part, 4));
        self::assertSame(
            '[Tool output compacted: web_search(query=Avatawork pricing) — 4200 chars omitted from earlier turn. Re-run tool if full details are needed.]',
            $projected,
        );
        // Same stub at distance 5 and distance 20 -> cache stable
        self::assertSame($projected, $compactor->projectResult($part, 20));
    }

    public function testPreservedToolsAndSmallOutputsAreNeverCompacted(): void
    {
        $compactor = new ToolOutputMicroCompactor(recentTurns: 4, maxAgedResultChars: 1500);

        $askPart = new ToolPart('call_ask', 'ask_questions', [], 'result', str_repeat('a', 3000));
        self::assertSame($askPart->result, $compactor->projectResult($askPart, 10));

        $smallPart = new ToolPart('call_small', 'web_read', [], 'result', 'Short answer');
        self::assertSame('Short answer', $compactor->projectResult($smallPart, 10));
    }

    public function testWorkspaceKnowledgeToolNeverReplaysRawPassagesOnAgedTurns(): void
    {
        $compactor = new ToolOutputMicroCompactor(recentTurns: 4, maxAgedResultChars: 1500);
        $part = new ToolPart(
            'call_kb',
            'search_workspace_knowledge',
            ['query' => 'confidential policy'],
            'result',
            '{"status":"sources_found","passages":[{"content":"secret"}]}',
        );

        $projected = $compactor->projectResult($part, 4);

        self::assertNotNull($projected);
        self::assertStringNotContainsString('secret', $projected);
        self::assertStringContainsString('Workspace knowledge search completed', $projected);
    }
}
