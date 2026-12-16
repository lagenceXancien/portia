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

    public function testSchemaExposesOptionalQueryParameter(): void
    {
        $tool = new ChatHistory($this->createMock(LibraryItemRepositoryInterface::class), isEnabled: true);
        $defs = $tool->getDefinitions();

        self::assertArrayHasKey('query', $defs['properties']);
        self::assertArrayHasKey('limit', $defs['properties']);
        self::assertSame([], $defs['required']);
    }
}
