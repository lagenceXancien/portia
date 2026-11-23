<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\RedirectResponse;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A process followed in the Chat (decision 3 of lot 11, 20/11): whoever launched it goes to the conversation it came
 * from; anyone else who may read its project to one of their own, made on the first visit and kept.
 */
#[Route(path: '/processes/runs/[uuid:id]/chat', method: RequestMethod::GET)]
class ProcessRunChatView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private ProcessRuns $runs,
        private WorkFolderRepositoryInterface $folders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        try {
            $run = $this->runs->get((string) $request->getAttribute('id'), (string) $workspace->getId());
            $folder = $this->folders->ofId(new Id((string) $run['payload']['folder_id']));
        } catch (Throwable) {
            return new RedirectResponse('/app/chat');
        }
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        try {
            $conversationId = $this->runs->threadFor($run, $user);
        } catch (Throwable $error) {
            error_log('process run ' . $run['id'] . ' chat: ' . $error->getMessage());
            $conversationId = null;
        }

        return new RedirectResponse($conversationId
            ? '/app/chat/' . $conversationId
            : '/app/work-folders/' . $run['payload']['task_folder_id'] . '?tab=todo');
    }
}
