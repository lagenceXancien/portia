<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\App\Workspace\AxBrainSettingsView;
use Presentation\RequestHandlers\App\Workspace\MicrosoftWorkspaceView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain and SharePoint, lot 1: the Microsoft setup lives in AX Brain ›
 * Settings; the former address forwards there with what Microsoft sent back.
 */
final class MicrosoftWorkspaceViewExperienceTest extends TestCase
{
    public function testTheFormerMicrosoftPageForwardsToAxBrainWithItsQueryString(): void
    {
        $request = new ServerRequest([], [], 'https://avatawork.localhost/app/workspace/microsoft?error=onboarding&reason=role_missing');

        $response = (new MicrosoftWorkspaceView())->handle($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app/workspace/ax-brain?error=onboarding&reason=role_missing', $response->getHeaderLine('Location'));
    }

    public function testThePersonalWorkspaceHasNoAxBrainPage(): void
    {
        $owner = $this->owner();
        $view = new AxBrainSettingsView($this->access($owner, $owner->getCurrentWorkspace()));

        $response = $view->handle($this->request($owner, $owner->getCurrentWorkspace()));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app/workspace?knowledge=personal-unavailable', $response->getHeaderLine('Location'));
    }

    public function testTheOwnerOfASharedWorkspaceOpensTheAxBrainPage(): void
    {
        $owner = $this->owner();
        $workspace = $owner->createWorkspace(new Name('Agence X'));
        $view = new AxBrainSettingsView($this->access($owner, $workspace));

        $response = $view->handle($this->request($owner, $workspace));

        self::assertInstanceOf(ViewResponse::class, $response);
    }

    private function owner(): UserEntity
    {
        return new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
    }

    private function access(UserEntity $owner, WorkspaceEntity $workspace): WorkspaceAccessControl
    {
        $access = $this->createMock(WorkspaceAccessControl::class);
        $access->expects(self::once())
            ->method('denyUnlessGranted')
            ->with(Permission::WORKSPACE_OWNER, $owner, $workspace);

        return $access;
    }

    private function request(UserEntity $owner, WorkspaceEntity $workspace): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(UserEntity::class, $owner)
            ->withAttribute(WorkspaceEntity::class, $workspace);
    }
}
