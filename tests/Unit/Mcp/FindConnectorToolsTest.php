<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Billing\Domain\ValueObjects\CreditCount;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\Repositories\ToolRepositoryInterface;
use Mcp\Infrastructure\Client\ResultRenderer;
use Mcp\Infrastructure\Tools\FindConnectorToolsTool;
use Mcp\Infrastructure\Tools\McpToolProvider;
use Mcp\Infrastructure\Tools\ToolBudget;
use Mcp\Infrastructure\Tools\ToolRunner;
use Mcp\Infrastructure\Views\ViewService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\ConnectorsFixture;
use Tests\Support\Fixtures;

/** A connected service with more tools than a message carries: the Chat finds the missing one by itself (25/12). */
final class FindConnectorToolsTest extends TestCase
{
    public function testAToolThatDidNotFitIsFoundThenStaysAtHand(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        ConnectorsFixture::allowConnectors($workspace);
        $connectors = $this->createMock(ConnectorRepositoryInterface::class);
        $fixture = new ConnectorsFixture($connectors);
        $more = [];
        for ($i = 0; $i < 30; $i++) {
            $more[] = ['name' => 'report_' . $i, 'description' => 'Reads a report.', 'inputSchema' => ['type' => 'object']];
        }
        $more[] = ['name' => 'archive_invoice', 'description' => 'Files it away.', 'inputSchema' => ['type' => 'object']];
        $fixture->connection($workspace, $user, 'Horizon', more: $more);
        $provider = $this->provider($fixture, $connectors);

        $asked = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Range la facture de mars');
        $offered = $provider->getToolsForMessage($asked);
        self::assertCount(ToolBudget::PER_CONNECTION + 1, $offered);
        self::assertNull($this->named($offered, 'archive_invoice'));

        $find = fn (string $query): string => $offered[FindConnectorToolsTool::LOOKUP_KEY]
            ->call($asked->getConversation(), $workspace, $user, null, ['query' => $query])->content;
        self::assertStringContainsString('archive', $find('zzz'));
        self::assertStringContainsString('archive_invoice', $find('horizon archive invoice'));
        $key = $this->named($provider->getToolsForMessage($asked), 'archive_invoice');
        self::assertNotNull($key);

        // Called, it is still there at the next message, in another request.
        $answer = MessageEntity::assistantMessage($asked->getConversation(), new PartCollection([
            new ToolPart('c1', $key, [], 'call'),
        ]), $asked, new CreditCount(0), $asked->getModel());
        $next = Fixtures::userMessage($asked->getConversation(), $user, 'Et celle de mai ?');
        $next->setParent($answer);
        $later = $this->provider($fixture, $connectors)->getToolsForMessage($next);
        self::assertSame($key, $this->named($later, 'archive_invoice'));
    }

    private function named(iterable $tools, string $name): ?string
    {
        foreach ($tools as $key => $tool) {
            if (str_contains((string) $key, $name)) {
                return $key;
            }
        }

        return null;
    }

    private function provider(ConnectorsFixture $fixture, ConnectorRepositoryInterface $connectors): McpToolProvider
    {
        $bare = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();

        return new McpToolProvider(
            $fixture->connections,
            $this->createMock(ToolRepositoryInterface::class),
            new ToolBudget(),
            $bare(ToolRunner::class),
            $bare(ResultRenderer::class),
            $bare(ViewService::class),
            new ConnectorPolicy($connectors, true, true),
        );
    }
}
