<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork\Chat;

use AgentWork\Infrastructure\Chat\WorkflowThread;
use PHPUnit\Framework\TestCase;

/** What the person wrote long before a step opens still reaches its hand-off (18/12). */
final class WorkflowThreadEarlierWordsTest extends TestCase
{
    public function testTheLatestOlderMessagesAreKeptOldestFirstAndCutShort(): void
    {
        $texts = array_map(static fn (int $n): string => 'message ' . $n, range(1, 85));
        $texts[] = '  ';
        $texts[] = str_repeat('a', 700);

        $kept = WorkflowThread::earlierWords($texts);

        self::assertCount(80, $kept);
        self::assertSame('message 7', $kept[0], 'the oldest ones leave first, the order stays');
        self::assertSame(400, mb_strlen($kept[79]));
        self::assertStringEndsWith('…', $kept[79]);
    }
}
