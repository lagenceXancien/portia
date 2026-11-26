<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Infrastructure\RuntimeProfile;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\App\RoutinesView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The Routines page (RoutinesView) opens with the Agents, never with the old watch. */
final class RoutinesViewTest extends TestCase
{
    public function testWithoutAgentsTheRoutinesPageRedirects(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $request = (new ServerRequest())->withAttribute(WorkspaceEntity::class, $workspace);

        foreach ([new ServerRequest(), $request] as $candidate) {
            $response = (new RoutinesView(new RuntimeProfile([])))->handle($candidate);
            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertSame('/app', $response->getHeaderLine('Location'));
        }
    }

    public function testTheFormerVeilleAddressLeadsToRoutinesWithItsLink(): void
    {
        $response = (new RoutinesView(new RuntimeProfile([])))
            ->handle((new ServerRequest())->withUri(new Uri('https://app.example.test/app/veille?folder_id=folder-1')));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app/routines?folder_id=folder-1', $response->getHeaderLine('Location'));
    }

    public function testWithAgentsThePageKeepsTheFolderAndProposalLinks(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $proposal = '0b6c1d2e-3f40-4a5b-8c6d-7e8f90a1b2c3';
        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withQueryParams(['folder_id' => ' folder-1 ', 'proposal' => $proposal]);
        $agents = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $workspace->getId()]]);

        $response = (new RoutinesView($agents))->handle($request);

        self::assertInstanceOf(ViewResponse::class, $response);
        self::assertSame('/templates/app/routines.twig', $response->getTemplate());
        self::assertSame([
            'agents_enabled' => true,
            'initial_folder_id' => 'folder-1',
            'initial_proposal_id' => $proposal,
        ], $response->getData());
    }
}
