<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork\Chat;

use AgentWork\Infrastructure\Chat\WorkflowThread;
use PHPUnit\Framework\TestCase;

/** What the person wrote long before a step opens still reaches its hand-off (18/12). */
final class WorkflowThreadEarlierWordsTest extends TestCase
{
    public function testEveryOlderMessageIsKeptInFullOldestFirst(): void
    {
        $long = str_repeat('a', 5000);

        $kept = WorkflowThread::earlierWords(['message 1', '  ', ...array_fill(0, 500, 'message'), $long]);

        self::assertCount(502, $kept, 'none is dropped, an empty one leaves');
        self::assertSame('message 1', $kept[0]);
        self::assertSame($long, $kept[501], 'none is cut');
    }
}
