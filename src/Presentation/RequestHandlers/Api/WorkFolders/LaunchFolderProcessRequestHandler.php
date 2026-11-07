<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** Launches a process on the folder: any member who can work in it (Yves, 24/10). */
#[Route(path: '/[uuid:id]/processes', method: RequestMethod::POST)]
final class LaunchFolderProcessRequestHandler extends WorkFolderTrackingApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ProcessRuns $runs,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $body = (array) $request->getParsedBody();
        $processId = (string) ($body['process_id'] ?? '');
        // The form filled at launch (07/11), by question.
        $answers = array_map('strval', array_filter((array) ($body['answers'] ?? []), 'is_scalar'));
        $run = $this->runs->launch($processId, $folder, $user, 0, $answers);

        return new JsonResponse($this->runs->view($run), StatusCode::CREATED);
    }
}
