<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name as AssistantName;
use Assistant\Domain\ValueObjects\Status;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class AssistantAccessControlTest extends TestCase
{
    public function testPrivateAssistantIsBoundToOwnerAndCurrentWorkspace(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $other = $this->user('other@example.test', 'Other');
        $assistant = $this->assistant($owner);

        $ac = $this->accessControl();

        self::assertTrue($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $owner,
            $assistant
        ));
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $other,
            $assistant
        ));

        $owner->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Other'));
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_EDIT,
            $owner,
            $assistant
        ));
    }

    public function testUseRequiresActiveStatusAndPlanGrant(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = $this->assistant($owner);
        $assistant->setVisibility(Visibility::PUBLIC);
        // Workspace custom assistants are governed by the custom-assistant
        // entitlement, not by the built-in assistant allow-list.
        $this->subscribe($owner->getCurrentWorkspace(), []);

        $ac = $this->accessControl();
        self::assertTrue($ac->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));

        $assistant->setStatus(Status::INACTIVE);
        self::assertFalse($ac->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));
    }

    public function testUseRejectsAssistantMissingFromPlan(): void
    {
        $owner = $this->user('owner@example.test', 'Owner');
        $assistant = new AssistantEntity(new AssistantName('System assistant'));
        $assistant->setVisibility(Visibility::PUBLIC);
        $this->subscribe($owner->getCurrentWorkspace(), []);

        self::assertFalse($this->accessControl()->isGranted(
            Permission::ASSISTANT_USE,
            $owner,
            $assistant
        ));
    }

    private function assistant(UserEntity $owner): AssistantEntity
    {
        $assistant = new AssistantEntity(new AssistantName('Assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);
        $assistant->setVisibility(Visibility::PRIVATE);

        return $assistant;
    }

    private function subscribe(WorkspaceEntity $workspace, array $assistants): void
    {
        $plan = new PlanEntity(
            new Title('Test'),
            new Price(0),
            BillingCycle::MONTHLY
        );
        $plan->setConfig(new PlanConfig([
            'assistants' => $assistants,
            'models' => null,
            'chat' => [
                'is_enabled' => true,
                'custom_assistants_cap' => null,
            ],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot()
        ));
    }

    private function accessControl(): AssistantAccessControl
    {
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);

        return new AssistantAccessControl(
            $this->createStub(Dispatcher::class),
            $models
        );
    }

    private function user(string $email, string $firstName): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName($firstName),
            new LastName('User')
        );
    }
}
