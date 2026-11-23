<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** 14/11: the chat failed on its first message with a folder attached; a conversation already under way still moves only once confirmed. */
final class ConversationFolderMoveTest extends TestCase
{
    public function testANewConversationStartsInItsFolderAndAnOngoingOneMovesOnlyOnceConfirmed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $prospect = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Ivoire Boissons', $user);
        $other = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Autre client', $user);

        $fresh = Fixtures::conversation($workspace, $user);
        self::assertFalse(GenerateMessageCommandHandler::movesFolder($fresh, $prospect), 'new and empty: it starts there');

        $ongoing = Fixtures::conversation($workspace, $user);
        $ongoing->addMessage(Fixtures::userMessage($ongoing, $user, 'Bonjour'));
        self::assertTrue(GenerateMessageCommandHandler::movesFolder($ongoing, $prospect), 'messages already written: a move');

        $filed = Fixtures::conversation($workspace, $user);
        $filed->setWorkFolder($prospect);
        self::assertFalse(GenerateMessageCommandHandler::movesFolder($filed, $prospect), 'same folder: nothing moves');
        self::assertTrue(GenerateMessageCommandHandler::movesFolder($filed, $other), 'another folder: a move');
    }
}
