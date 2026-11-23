<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Workspace\Domain\ValueObjects\Name;

/** 12/11: each plan says which workspace it is for. */
final class PlanWorkspaceKindTest extends TestCase
{
    public function testAPlanFitsTheWorkspacesItIsMadeFor(): void
    {
        [$user, $personal] = Fixtures::userAndWorkspace();
        $shared = $user->createWorkspace(new Name('Agence'));

        $both = new PlanConfig([]);
        $forPersonal = new PlanConfig(['workspace_kind' => 'personal']);
        $forTeams = new PlanConfig(['workspace_kind' => 'shared']);

        // A plan kept before the setting fits both, as before.
        self::assertNull($both->workspaceKind);
        self::assertTrue($both->fits($personal));
        self::assertTrue($both->fits($shared));

        self::assertTrue($forPersonal->fits($personal));
        self::assertFalse($forPersonal->fits($shared));
        self::assertTrue($forTeams->fits($shared));
        self::assertFalse($forTeams->fits($personal));

        // An empty choice in the form, or an unknown word, means both.
        self::assertNull((new PlanConfig(['workspace_kind' => '']))->workspaceKind);
        self::assertNull((new PlanConfig(['workspace_kind' => 'team']))->workspaceKind);
        self::assertSame('shared', $forTeams->jsonSerialize()['workspace_kind']);
    }
}
