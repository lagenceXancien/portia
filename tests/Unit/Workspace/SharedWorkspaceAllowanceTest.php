<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use User\Domain\Entities\AdminRoleEntity;
use User\Domain\ValueObjects\AdminPermission;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Workspace\Domain\ValueObjects\Email;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\WorkspaceCap;
use Workspace\Application\SharedWorkspaceAllowance;
use Workspace\Domain\Exceptions\PersonalWorkspaceMembersException;
use Workspace\Domain\Exceptions\WorkspacePlanRequiredException;
use Workspace\Domain\ValueObjects\Name;

/** 12/11: shared workspaces come with the plan of the personal one; a personal one holds nobody else. */
final class SharedWorkspaceAllowanceTest extends TestCase
{
    private function onPlan(array $config): array
    {
        [$user, $personal] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Essai'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig($config));
        $personal->subscribe(new SubscriptionEntity($personal, $plan->getSnapshot()));

        return [$user, $personal];
    }

    public function testThePlanOfThePersonalWorkspaceSaysHowManySharedOnes(): void
    {
        [$user] = $this->onPlan(['shared_workspaces' => 2]);
        self::assertTrue($user->getCurrentWorkspace()->isPersonal());
        self::assertSame(2, SharedWorkspaceAllowance::left($user));

        $user->createWorkspace(new Name('Agence'));
        // The personal workspace is not counted.
        self::assertSame(1, SharedWorkspaceAllowance::left($user));
        $user->createWorkspace(new Name('Studio'));
        self::assertSame(0, SharedWorkspaceAllowance::left($user));
    }

    public function testNoPlanNoSharedWorkspaceAndAnOldPlanKeepsWhatItAllowed(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        self::assertSame(0, SharedWorkspaceAllowance::left($user));

        [$old] = $this->onPlan([]);
        self::assertNull(SharedWorkspaceAllowance::left($old));
        self::assertNull((new PlanConfig(['shared_workspaces' => '']))->sharedWorkspaces);
        self::assertSame(0, (new PlanConfig(['shared_workspaces' => -1]))->sharedWorkspaces);
        self::assertSame(3, (new PlanConfig(['shared_workspaces' => 3]))->jsonSerialize()['shared_workspaces']);
    }

    public function testAnAdministratorsLimitOnThePersonAndTheSitesLimitStillHold(): void
    {
        // The site counts every workspace owned, the personal one included.
        [$user] = $this->onPlan(['shared_workspaces' => 5]);
        self::assertSame(1, SharedWorkspaceAllowance::left($user, 2));
        self::assertSame(1, SharedWorkspaceAllowance::left($user, '2'));
        self::assertSame(5, SharedWorkspaceAllowance::left($user, ''));

        // A limit set on the person is the exception, and wins over the plan.
        $user->setWorkspaceCap(new WorkspaceCap(4));
        self::assertSame(3, SharedWorkspaceAllowance::left($user));

        // An administrator whose role lifts the plan limits is not held to a plan (the super administrator has it).
        [$admin] = $this->onPlan(['shared_workspaces' => 0]);
        $admin->setAdminRole(AdminRoleEntity::superAdministrator());
        self::assertNull(SharedWorkspaceAllowance::left($admin));

        // Any other back-office role stays held to the plan (decision of 24/11).
        [$support] = $this->onPlan(['shared_workspaces' => 0]);
        $support->setAdminRole(new AdminRoleEntity('Support', null, [AdminPermission::USERS_VIEW]));
        self::assertSame(0, SharedWorkspaceAllowance::left($support));
        $support->setAdminRole(new AdminRoleEntity('Support +', null, [AdminPermission::USERS_VIEW, AdminPermission::LIMITS_BYPASS]));
        self::assertNull(SharedWorkspaceAllowance::left($support));
    }

    public function testAPersonalWorkspaceHoldsNobodyElse(): void
    {
        [$user, $personal] = $this->onPlan(['shared_workspaces' => 1]);
        try {
            $personal->invite(new Email('awa@example.test'));
            self::fail('someone invited into a personal workspace');
        } catch (PersonalWorkspaceMembersException) {
            self::assertCount(0, iterator_to_array($personal->getInvitations()));
        }

        // A shared workspace takes members under a plan of its own.
        $shared = $user->createWorkspace(new Name('Agence'));
        try {
            $shared->invite(new Email('awa@example.test'));
            self::fail('someone invited into a workspace without a plan');
        } catch (WorkspacePlanRequiredException) {
            self::assertCount(0, iterator_to_array($shared->getInvitations()));
        }
        $plan = new PlanEntity(new Title('Équipe'), new Price(0), BillingCycle::MONTHLY);
        $shared->subscribe(new SubscriptionEntity($shared, $plan->getSnapshot()));
        self::assertSame('awa@example.test', $shared->invite(new Email('awa@example.test'))->getEmail()->value);
    }
}
