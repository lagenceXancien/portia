<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionAttempts;
use AgentWork\Application\MissionService;
use AgentWork\Infrastructure\Anthropic\SessionConfiguration;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

final class Mission400AndAttemptCostTest extends TestCase
{
    public function testNormalizeInputSchemaConvertsEmptyPropertiesArrayToJsonObject(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [],
            'additionalProperties' => false,
        ];

        $normalized = SessionConfiguration::normalizeInputSchema($schema);
        $json = json_encode($normalized, JSON_THROW_ON_ERROR);

        self::assertSame('{"type":"object","properties":{},"additionalProperties":false}', $json);
    }

    public function testNormalizeInputSchemaConvertsNestedEmptyPropertiesAndPreservesLists(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'nested' => [
                    'type' => 'object',
                    'properties' => [],
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['fast', 'standard'],
                ],
            ],
            'required' => ['mode'],
        ];

        $normalized = SessionConfiguration::normalizeInputSchema($schema);
        $json = json_encode($normalized, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"nested":{"type":"object","properties":{}}', $json);
        self::assertStringContainsString('"enum":["fast","standard"]', $json);
        self::assertStringContainsString('"required":["mode"]', $json);
    }

    public function testPreviousCostTreatsUnstartedPriorAttemptAsZeroInsteadOfDeadlocking(): void
    {
        $store = $this->sqliteStore();
        $mission = $store->create('mission', 'ws-1', 'user-1', 'm1', [
            'prompt' => 'Make a video',
            'sources' => [],
            'configuration' => ['model' => 'claude-sonnet-5-5', 'sources' => []],
            'session_id' => null,
            'session_creation_started' => false,
            'charged_credits' => null,
        ], null, 'reconciliation');

        $attempts = new MissionAttempts($store);
        $mission = $attempts->ensure($mission);
        $mission = $attempts->begin($mission, ['model' => 'claude-sonnet-5-5', 'sources' => []], 'retry-1');

        self::assertSame(0.0, $attempts->previousCost($mission));
    }

    public function testPreviousCostStillRequiresReconciliationWhenPriorSessionStarted(): void
    {
        $store = $this->sqliteStore();
        $mission = $store->create('mission', 'ws-1', 'user-1', 'm2', [
            'prompt' => 'Make a video',
            'sources' => [],
            'configuration' => ['model' => 'claude-sonnet-5-5', 'sources' => []],
            'session_id' => 'sess_abc123',
            'session_creation_started' => true,
            'charged_credits' => null,
        ], null, 'reconciliation');

        $attempts = new MissionAttempts($store);
        $mission = $attempts->ensure($mission);
        $mission = $attempts->begin($mission, ['model' => 'claude-sonnet-5-5', 'sources' => []], 'retry-1');

        self::assertNull($attempts->previousCost($mission));
    }

    public function testPublicViewExposesCancelRequestedFlag(): void
    {
        $mission = [
            'id' => 'm-1',
            'workspace_id' => 'ws-1',
            'owner_id' => 'user-1',
            'status' => 'running',
            'revision' => 3,
            'created_at' => 1700000000,
            'payload' => [
                'prompt' => 'Test',
                'observed_credits' => 0,
                'charged_credits' => null,
                'collaborators' => [],
                'configuration' => ['provider' => 'anthropic_managed_agents'],
                'cancel_requested' => true,
            ],
        ];

        $view = MissionService::publicView($mission, 'user-1');

        self::assertTrue($view['cancel_requested']);
    }

    private function sqliteStore(): MissionStore
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }

        return new MissionStore($db);
    }
}
