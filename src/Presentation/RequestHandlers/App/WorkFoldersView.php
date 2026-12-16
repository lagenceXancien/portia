<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\ViewResponse;
use Presentation\Services\ProjectPreparation;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/work-folders', method: RequestMethod::GET)]
class WorkFoldersView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(private ProjectPreparation $preparation)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        // « Préparer le projet avec l'IA » (lot 9 of « Projets »): its price, said before; none when the plan lacks its AI.
        return new ViewResponse('/templates/app/work-folders.twig', [
            'preparation_credits' => $this->preparation->price($workspace)?->jsonSerialize(),
        ]);
    }
}
