<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Billing\Application\Services\WorkspaceCreditMonitor;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\Services\OperationalAlerts;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkspaceCreditMonitorTest extends TestCase
{
    private MissionStore $store;
    private OperationalAlerts $alerts;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);
        $this->alerts = new OperationalAlerts($this->store);
    }

    public function testThresholdTransitionsHysteresisAndAutoResolve(): void
    {
        $wsId = '11111111-1111-4111-8111-111111111111';
        $ownerId = '22222222-2222-4222-8222-222222222222';
        $monitor = new WorkspaceCreditMonitor($this->store, $this->alerts);

        // 1. Default config for a workspace with a 1000-credit monthly plan is enabled, 20%.
        $wsHealthy = $this->mockWorkspace($wsId, $ownerId, 600.0, 1000.0);
        $cfg = $monitor->getConfig($wsHealthy);
        self::assertTrue($cfg['enabled']);
        self::assertSame('percent', $cfg['threshold_mode']);
        self::assertSame(20, $cfg['threshold_value']);
        self::assertSame('ok', $monitor->evaluateWorkspace($wsHealthy));
        self::assertCount(0, $this->alerts->openForUser($wsId, $ownerId));

        // 2. Balance drops to 180 (18% <= 20%) -> transitions ok -> low (preventive notice only, no Mes tâches blocker yet).
        $wsLow = $this->mockWorkspace($wsId, $ownerId, 180.0, 1000.0);
        self::assertSame('low', $monitor->evaluateWorkspace($wsLow));
        self::assertCount(0, $this->alerts->openForUser($wsId, $ownerId));

        // 3. Balance hits 0 -> transitions low -> exhausted AND creates deduplicated credits_low task in Mes tâches!
        $wsEmpty = $this->mockWorkspace($wsId, $ownerId, 0.0, 1000.0);
        self::assertSame('exhausted', $monitor->evaluateWorkspace($wsEmpty));
        $open = $this->alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $open);
        self::assertSame(OperationalAlerts::CREDITS_LOW, $open[0]['type']);
        self::assertSame('/app/billing/packs', $open[0]['href']);
        self::assertSame('Top up credits', $open[0]['action_label']);

        // Repeated evaluation stays deduplicated (still 1 alert).
        self::assertSame('exhausted', $monitor->evaluateWorkspace($wsEmpty));
        self::assertCount(1, $this->alerts->openForUser($wsId, $ownerId));

        // 4. Small top-up to 220 (22%) is inside the 5% hysteresis band (20% + 5% = 25%): resolves exhausted -> low, does NOT re-arm ok yet.
        $wsBand = $this->mockWorkspace($wsId, $ownerId, 220.0, 1000.0);
        self::assertSame('low', $monitor->evaluateWorkspace($wsBand));
        // Since balance > 0, the exhausted blocker in Mes tâches is resolved immediately!
        self::assertCount(0, $this->alerts->openForUser($wsId, $ownerId));

        // 5. Full top-up to 400 (40% >= 25%) -> re-arms back to ok!
        $wsTopped = $this->mockWorkspace($wsId, $ownerId, 400.0, 1000.0);
        self::assertSame('ok', $monitor->evaluateWorkspace($wsTopped));
    }

    public function testReactiveInsufficientCreditsAndUnlimitedWorkspace(): void
    {
        $wsId = '33333333-3333-4333-8333-333333333333';
        $ownerId = '44444444-4444-4444-8444-444444444444';
        $monitor = new WorkspaceCreditMonitor($this->store, $this->alerts);

        // Reactive trigger when a webhook/process hits InsufficientCreditsException.
        $ws = $this->mockWorkspace($wsId, $ownerId, 5.0, null);
        $monitor->onInsufficientCredits($ws, 'Nouveau prospect');
        $open = $this->alerts->openForUser($wsId, $ownerId);
        self::assertCount(1, $open);
        self::assertSame(OperationalAlerts::CREDITS_LOW, $open[0]['type']);
        self::assertStringContainsString('Nouveau prospect', $open[0]['summary']);

        // Unlimited workspace (totalCreditCount === null) always stays ok and resolves any stale alert.
        $wsUnlimited = $this->mockWorkspace($wsId, $ownerId, null, null);
        self::assertSame('ok', $monitor->evaluateWorkspace($wsUnlimited));
        self::assertCount(0, $this->alerts->openForUser($wsId, $ownerId));
    }

    public function testSaveConfigValidatesAndUpdatesThresholds(): void
    {
        $wsId = '55555555-5555-4555-8555-555555555555';
        $ownerId = '66666666-6666-4666-8666-666666666666';
        $monitor = new WorkspaceCreditMonitor($this->store, $this->alerts);

        $ws = $this->mockWorkspace($wsId, $ownerId, 250.0, 1000.0);
        $owner = $this->createMock(UserEntity::class);
        $owner->method('getId')->willReturn(new Id($ownerId));

        $saved = $monitor->saveConfig($ws, $owner, [
            'enabled' => true,
            'threshold_mode' => 'percent',
            'threshold_value' => 30,
        ]);
        self::assertSame(30, $saved['threshold_value']);
        // 250/1000 = 25% <= 30% -> immediately evaluated to low!
        self::assertSame('low', $saved['state']);

        // Disabling alerts must be respected strictly by onInsufficientCredits() (zero ping-pong spam).
        $monitor->saveConfig($ws, $owner, [
            'enabled' => false,
            'threshold_mode' => 'percent',
            'threshold_value' => 30,
        ]);
        $monitor->onInsufficientCredits($ws, 'Nouveau prospect');
        self::assertCount(0, $this->alerts->openForUser($wsId, $ownerId));
    }

    public function testSweepAllRoundRobinCursorCoversWorkspacesBeyondBatchCap(): void
    {
        $ownerId = '22222222-2222-4222-8222-222222222222';
        $ws1 = $this->mockWorkspace('11111111-1111-4111-8111-111111111101', $ownerId, 500.0, 1000.0);
        $ws2 = $this->mockWorkspace('11111111-1111-4111-8111-111111111102', $ownerId, 500.0, 1000.0);
        $ws3 = $this->mockWorkspace('11111111-1111-4111-8111-111111111103', $ownerId, 0.0, 1000.0);

        $repo = $this->createMock(\Workspace\Domain\Repositories\WorkspaceRepositoryInterface::class);
        $repo->method('getIterator')->willReturnCallback(
            static fn (): \ArrayIterator => new \ArrayIterator([$ws1, $ws2, $ws3]),
        );

        $monitor = new WorkspaceCreditMonitor($this->store, $this->alerts, $repo);

        // Pass 1 (cap 2): checks ws1 & ws2, persists cursor_offset = 2.
        $pass1 = $monitor->sweepAll(2, 30.0, true);
        self::assertTrue($pass1['ran']);
        self::assertSame(2, $pass1['checked']);
        self::assertSame(0, $pass1['exhausted']);
        self::assertCount(0, $this->alerts->openForUser('11111111-1111-4111-8111-111111111103', $ownerId));

        // Pass 2 (cap 2): resumes at cursor_offset = 2, checks ws3 -> detects exhausted & resets cursor to 0!
        $pass2 = $monitor->sweepAll(2, 30.0, true);
        self::assertTrue($pass2['ran']);
        self::assertSame(1, $pass2['checked']);
        self::assertSame(1, $pass2['exhausted']);
        self::assertCount(1, $this->alerts->openForUser('11111111-1111-4111-8111-111111111103', $ownerId));
    }

    private function mockWorkspace(string $wsId, string $ownerId, ?float $totalCredits, ?float $planCredits): WorkspaceEntity
    {
        $owner = $this->createMock(UserEntity::class);
        $owner->method('getId')->willReturn(new Id($ownerId));

        $ws = $this->createMock(WorkspaceEntity::class);
        $ws->method('getId')->willReturn(new Id($wsId));
        $ws->method('getOwner')->willReturn($owner);
        $ws->method('getTotalCreditCount')->willReturn(new CreditCount($totalCredits));

        if ($planCredits !== null) {
            $plan = $this->createMock(PlanSnapshotEntity::class);
            $plan->method('getCreditCount')->willReturn(new CreditCount($planCredits));
            $sub = $this->createMock(SubscriptionEntity::class);
            $sub->method('getPlan')->willReturn($plan);
            $ws->method('getSubscription')->willReturn($sub);
        } else {
            $ws->method('getSubscription')->willReturn(null);
        }

        return $ws;
    }
}
