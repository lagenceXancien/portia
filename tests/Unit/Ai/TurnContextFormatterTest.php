<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\TurnContextFormatter;
use PHPUnit\Framework\TestCase;

final class TurnContextFormatterTest extends TestCase
{
    /**
     * An answer that ended on tool calls is followed by one user turn holding
     * their results and the person's next words. Claude answers 400 when
     * anything comes before the results.
     */
    public function testTheResultsOfTheLastToolsStayAheadOfTheContext(): void
    {
        $sent = (new TurnContextFormatter())->attachToAnthropicMessages([
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 'a', 'name' => 'workflow', 'input' => []],
                ['type' => 'tool_use', 'id' => 'b', 'name' => 'suggest_follow_ups', 'input' => []],
            ]],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'a', 'content' => 'one'],
                ['type' => 'tool_result', 'tool_use_id' => 'b', 'content' => 'two'],
                ['type' => 'text', 'text' => 'Avatawork'],
            ]],
        ], ['It is Tuesday.']);

        $last = $sent[1]['content'];
        self::assertSame(['tool_result', 'tool_result', 'text', 'text'], array_column($last, 'type'));
        self::assertStringContainsString('It is Tuesday.', $last[2]['text']);
        self::assertSame('Avatawork', $last[3]['text']);
    }

    public function testTheContextOpensATurnThatHoldsNoResult(): void
    {
        $sent = (new TurnContextFormatter())->attachToAnthropicMessages(
            [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hello']]]],
            ['It is Tuesday.'],
        );

        self::assertStringContainsString('It is Tuesday.', $sent[0]['content'][0]['text']);
        self::assertSame('Hello', $sent[0]['content'][1]['text']);
    }
}
