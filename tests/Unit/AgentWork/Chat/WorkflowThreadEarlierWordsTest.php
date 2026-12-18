<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork\Chat;

use AgentWork\Infrastructure\Chat\WorkflowThread;
use PHPUnit\Framework\TestCase;

/** What the person wrote long before a step opens still reaches its hand-off (18/12). */
final class WorkflowThreadEarlierWordsTest extends TestCase
{
    public function testEveryOlderMessageIsKeptOldestFirstAndCutShorterWhenTheyAreMany(): void
    {
        $long = str_repeat('a', 700);
        $few = WorkflowThread::earlierWords(['message 1', '  ', $long]);
        $many = WorkflowThread::earlierWords([...array_fill(0, 499, 'message'), $long]);

        self::assertSame('message 1', $few[0], 'the order stays, an empty one leaves');
        self::assertSame(400, mb_strlen($few[1]));
        self::assertStringEndsWith('…', $few[1]);
        self::assertCount(500, $many, 'none is dropped');
        self::assertSame(120, mb_strlen($many[499]));
    }
}
