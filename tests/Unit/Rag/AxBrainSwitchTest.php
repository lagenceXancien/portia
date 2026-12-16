<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Rag\Application\Services\AxBrainSwitch;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

// The plugin class decides the platform switch; load the versioned package.
require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/SearchWorkspaceKnowledge.php';

/**
 * AX Brain and SharePoint, lot 1: the administration's switch and the
 * owner's switch, read together by the pages.
 */
final class AxBrainSwitchTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (['PINECONE_GLOBAL_ENABLED' => 'true', 'PINECONE_API_VERSION' => '2026-04',
            'PINECONE_REFERENCE_KEY' => 'test-only-reference-key-with-32-characters', 'PINECONE_REGION' => 'eu'] as $key => $value) {
            $this->previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
    }

    public function testSharePointOffAtThePlatformClosesAxBrainWhateverTheWorkspaceSays(): void
    {
        $switch = new AxBrainSwitch($this->connections(true), $this->policy(true), null);

        $flags = $switch->flags($this->workspace(true));

        self::assertFalse($flags['platform']);
        self::assertSame('SHAREPOINT_DISABLED', $flags['reason']);
        self::assertTrue($flags['workspace']);
        self::assertFalse($flags['active']);
    }

    public function testTheOwnerSwitchOpensAxBrainOnceThePlatformAllowsIt(): void
    {
        $workspace = $this->workspace(true);

        $off = (new AxBrainSwitch($this->connections(false), $this->policy(true), true))->flags($workspace);
        $on = (new AxBrainSwitch($this->connections(true), $this->policy(true), true))->flags($workspace);

        self::assertTrue($off['platform']);
        self::assertNull($off['reason']);
        self::assertFalse($off['active'], 'the owner has not turned it on');
        self::assertTrue($on['active']);
    }

    public function testThePlatformReasonsAreReportedAsThePolicyNamesThem(): void
    {
        $globallyOff = new AxBrainSwitch($this->connections(true), $this->policy(false), true);
        $planWithout = new AxBrainSwitch($this->connections(true), $this->policy(true), true);

        self::assertSame('KNOWLEDGE_DISABLED', $globallyOff->flags($this->workspace(true))['reason']);
        self::assertSame('WORKSPACE_KNOWLEDGE_NOT_INCLUDED', $planWithout->flags($this->workspace(false))['reason']);
    }

    private function workspace(bool $knowledgeInPlan): WorkspaceEntity
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Agence X'));
        $plan = new PlanEntity(new Title('Knowledge'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['tools' => ['search_workspace_knowledge' => $knowledgeInPlan]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        return $workspace;
    }

    private function connections(bool $enabled): RagWorkspaceConnectionRepositoryInterface
    {
        $connection = $this->createMock(RagWorkspaceConnectionEntity::class);
        $connection->method('isEnabled')->willReturn($enabled);
        $connections = $this->createMock(RagWorkspaceConnectionRepositoryInterface::class);
        $connections->method('findForWorkspace')->willReturn($connection);

        return $connections;
    }

    private function policy(bool $globallyEnabled): WorkspaceKnowledgePolicyService
    {
        return new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService($globallyEnabled));
    }
}
