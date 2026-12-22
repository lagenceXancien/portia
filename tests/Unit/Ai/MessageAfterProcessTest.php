<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart};
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/** A message that waited while a process wrote follows it, instead of opening a second branch (audit 22/12). */
final class MessageAfterProcessTest extends TestCase
{
    public function testAMessageFollowsWhatTheProcessWroteButAnEditedOneKeepsItsBranch(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $say = static fn (string $text, ?MessageEntity $parent): MessageEntity => MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([new TextPart($text)]),
            $parent,
            new CreditCount(0),
            new Model('m'),
        );
        $question = MessageEntity::userMessage($conversation, new PartCollection([new TextPart('Q')]), $user, new Model('m'), new CreditCount(0), null);
        $answer = $say('Réponse', $question);
        $note = $say('Étape finie', $answer);
        $note->addMeta('process_handoff', true);
        $next = $say('À vous', $note);
        $next->addMeta('process_handoff', true);

        self::assertSame($next, GenerateMessageCommandHandler::afterProcessMessages($conversation, $answer));
        self::assertSame($question, GenerateMessageCommandHandler::afterProcessMessages($conversation, $question));
    }
}
