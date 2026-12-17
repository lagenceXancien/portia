<?php

declare(strict_types=1);

namespace Tests\Unit\Ai\Tools;

use Ai\Application\Services\LinkedConversationStarter;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\ProposeConversation;
use PHPUnit\Framework\TestCase;

/** « Continue here » — or anything that is not « new » — starts nothing and resumes the turn here. */
final class ProposeConversationTest extends TestCase
{
    public function testAnythingButNewContinuesHereWithoutStartingAConversation(): void
    {
        $starter = $this->createMock(LinkedConversationStarter::class);
        $starter->expects($this->never())->method('start');

        $tool = new ProposeConversation($starter, true);
        $call = new ToolPart('t1', ProposeConversation::LOOKUP_KEY, ['title' => 'Recette', 'brief' => 'Une recette'], 'call', null);
        $conversation = $this->createMock(ConversationEntity::class);

        foreach ([['choice' => 'here'], ['declined' => true], ['choice' => 'other']] as $answers) {
            $this->assertSame('here', $tool->normalizeAnswer($conversation, $call, $answers)['choice']);
        }
    }
}
