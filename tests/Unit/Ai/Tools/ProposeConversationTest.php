<?php

declare(strict_types=1);

namespace Tests\Unit\Ai\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\ProposeConversation;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Http\AfterResponse;

/** « Continue here » — or anything that is not « new » — starts nothing and resumes the turn here. */
final class ProposeConversationTest extends TestCase
{
    public function testAnythingButNewContinuesHereWithoutStartingAConversation(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects($this->never())->method('dispatch');
        $after = (new \ReflectionClass(AfterResponse::class))->newInstanceWithoutConstructor();

        $tool = new ProposeConversation($dispatcher, $after, null, true);
        $call = new ToolPart('t1', ProposeConversation::LOOKUP_KEY, ['title' => 'Recette', 'brief' => 'Une recette'], 'call', null);
        $conversation = $this->createMock(ConversationEntity::class);

        foreach ([['choice' => 'here'], ['declined' => true], ['choice' => 'other']] as $answers) {
            $this->assertSame('here', $tool->normalizeAnswer($conversation, $call, $answers)['choice']);
        }

        $this->assertSame([], (new \ReflectionProperty(AfterResponse::class, 'tasks'))->getValue($after));
    }
}
