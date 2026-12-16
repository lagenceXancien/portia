<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $task = $this->findTask($request, $this->tasks, Permission::WORK_FOLDER_EDIT);
        // The task's own page goes with it, to the trash (essai 15/12: unticked tasks left their pages in the folder).
        $document = $task->getDocument();
        if ($document->getExternalId()->value === 'work-folder-task:' . $task->getId() . ':document' && !$document->isTrashed()) {
            $document->trash($request->getAttribute(UserEntity::class));
        }

        $this->tasks->remove($task)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}
