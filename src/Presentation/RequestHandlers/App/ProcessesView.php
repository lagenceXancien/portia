<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\ViewResponse;
use Presentation\Services\BrainstormChatContext;
use Workspace\Domain\Entities\WorkspaceEntity;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** « Processes » (trou n°13): the workspace's processes, drawn as blocks joined by arrows. */
#[Route(path: '/processes', method: RequestMethod::GET)]
class ProcessesView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(private BrainstormChatContext $brainstorm)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request);

        // The side chat (12/11): the panel the studios already have, where the plan sells it.
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $chat = $this->brainstorm->forModule('processes', __('Process assistant'), $workspace);
        if ($chat !== []) {
            $chat['brainstorm_hint'] = __('Describe the process, or the change you want. The assistant rewrites it; “Redraw” shows it on the drawing.');
        }

        return new ViewResponse('/templates/app/processes.twig', $chat);
    }
}
