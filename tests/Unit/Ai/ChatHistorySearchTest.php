<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ConversationSummaryEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;

final class ChatHistorySearchTest extends TestCase
{
    public function testQueryUsesEpisodicSummariesWhenAvailable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $currentConv = Fixtures::conversation($workspace, $user);

        $pastConv = Fixtures::conversation($workspace, $user);
        $pastConv->setTitle(new Title('Migration Cloud ACME'));
        $lastMsg = MessageEntity::userMessage($pastConv, new Content('We chose Frankfurt region.'), $user, new Model('m'), new CreditCount(0));

        $summary = new ConversationSummaryEntity(
            $pastConv,
            $lastMsg->getId()->getValue(),
            'Decided on Frankfurt EU region and 40k EUR annual budget for ACME cloud migration.',
            'acme, frankfurt, cloud, migration, budget',
        );

        $summaries = $this->createMock(ConversationSummaryRepositoryInterface::class);
        $summaries->expects(self::once())
            ->method('searchForUser')
            ->with($user, $workspace, 'ACME budget Frankfurt', 10)
            ->willReturn([$summary]);

        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')
            ->with(self::callback(fn(Id $id): bool => $id->getValue()->toString() === $pastConv->getId()->getValue()->toString()))
            ->willReturn($pastConv);

        $tool = new ChatHistory($repo, isEnabled: true, summaries: $summaries);
        $response = $tool->call($currentConv, $workspace, $user, null, ['query' => 'ACME budget Frankfurt']);

        self::assertStringContainsString('Frankfurt EU region', $response->content);
        self::assertStringContainsString('Migration Cloud ACME', $response->content);
        self::assertStringContainsString('episodic_summary', $response->content);
    }

    public function testTheMessagesOfAConversationAreReadAsTheyWereWritten(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$stranger, $elsewhere] = Fixtures::userAndWorkspace();
        $model = new Model('m');
        $conversation = Fixtures::conversation($workspace, $user);
        $asked = MessageEntity::userMessage(
            $conversation,
            new Content('Le devis de Marc : 1 240 €, sans remise.'),
            $user,
            $model,
            new CreditCount(0),
        );
        $long = MessageEntity::assistantMessage(
            $conversation,
            new Content(str_repeat('Rappel. ', 6000) . 'Livraison à Dakar.'),
            $asked,
            new CreditCount(0),
            $model,
        );
        MessageEntity::userMessage($conversation, new Content('Merci.'), $user, $model, new CreditCount(0), $long);
        $theirs = Fixtures::conversation($elsewhere, $stranger);
        MessageEntity::userMessage($theirs, new Content('Un devis secret.'), $stranger, $model, new CreditCount(0));
        $private = Fixtures::conversation($workspace, $stranger);
        MessageEntity::userMessage($private, new Content('Un devis privé.'), $stranger, $model, new CreditCount(0));
        $known = [];
        foreach ([$conversation, $theirs, $private] as $item) {
            $known[(string) $item->getId()] = $item;
        }
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturnCallback(static fn (Id $id) => $known[(string) $id]);
        $tool = new ChatHistory($repo, isEnabled: true);
        $read = static fn (array $params): string => $tool
            ->call(Fixtures::conversation($workspace, $user), $workspace, $user, null, $params)->content;

        $first = $read(['conversation' => (string) $conversation->getId()]);
        self::assertStringContainsString('1 240 €, sans remise', $first);
        self::assertStringContainsString('page 1 of 4', $first);
        self::assertStringContainsString(
            'Livraison à Dakar.',
            $read(['conversation' => (string) $conversation->getId(), 'page' => 4]),
        );

        // The words are found where they were said, the closest first.
        $found = $read(['conversation' => (string) $conversation->getId(), 'query' => 'devis Marc remise']);
        self::assertStringContainsString('page 1 of 1', $found);
        self::assertStringNotContainsString('Merci.', $found);
        self::assertStringContainsString('No message', $read([
            'conversation' => (string) $conversation->getId(), 'query' => 'Antananarivo',
        ]));

        // Another client's, or a colleague's own: as if it did not exist.
        foreach ([$theirs, $private] as $closed) {
            $answer = $read(['conversation' => (string) $closed->getId()]);
            self::assertStringContainsString('no conversation with this id', $answer);
            self::assertStringNotContainsString('devis', $answer);
        }
        self::assertStringContainsString('1 240 €', $tool
            ->call($conversation, $workspace, $user, null, ['conversation' => 'this'])->content);
    }

    public function testSchemaExposesOptionalQueryParameter(): void
    {
        $tool = new ChatHistory($this->createMock(LibraryItemRepositoryInterface::class), isEnabled: true);
        $defs = $tool->getDefinitions();

        self::assertArrayHasKey('query', $defs['properties']);
        self::assertArrayHasKey('limit', $defs['properties']);
        self::assertSame([], $defs['required']);
    }
}
