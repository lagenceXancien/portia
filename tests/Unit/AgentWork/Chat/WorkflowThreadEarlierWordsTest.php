<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork\Chat;

use AgentWork\Infrastructure\Chat\WorkflowThread;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Fixtures;

/** What the person wrote long before a step opens still reaches its hand-off (18/12). */
final class WorkflowThreadEarlierWordsTest extends TestCase
{
    public function testEveryOlderMessageOfThePersonIsKeptInFullOldestFirst(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = new ConversationEntity($workspace, $user);
        $model = new Model('test');
        $long = 'Décision : bleu nuit. ' . str_repeat('a', 5000);
        $last = null;
        foreach ([$long, ...array_map(static fn (int $n): string => 'message ' . $n, range(1, 30))] as $text) {
            $last = MessageEntity::userMessage($conversation, new Content($text), $user, $model, new CreditCount(0), $last);
            $last = MessageEntity::assistantMessage($conversation, new Content('Noté.'), $last, new CreditCount(0), $model);
        }
        $class = new ReflectionClass(WorkflowThread::class);
        $method = $class->getMethod('earlierWords');

        $kept = $method->invoke($class->newInstanceWithoutConstructor(), $conversation, 14);

        // 31 messages of the person; the last 7 are among the 14 recent turns.
        self::assertCount(24, $kept, 'none is dropped, Portia\'s answers and the recent turns are left out');
        self::assertSame($long, $kept[0], 'oldest first, none is cut');
        self::assertSame('message 23', $kept[23]);
    }
}
