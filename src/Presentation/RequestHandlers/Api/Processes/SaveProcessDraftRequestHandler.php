<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Keeps the draft of a process at each change (lot 5, 09/11): runs go on with the version published. */
#[Route(path: '/draft', method: RequestMethod::POST)]
final class SaveProcessDraftRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private WorkspaceAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $input = json_decode(json_encode($request->getParsedBody() ?? []), true);
        // 12/11: a member keeps the draft they started; the others are the managers'.
        $manages = $this->access->canManageWorkspace($user, $workspace);
        $processId = (string) ($input['id'] ?? '');
        $row = $processId !== '' ? $this->templates->get($processId, (string) $workspace->getId(), true) : null;
        if (!$manages && $row !== null && !ProcessTemplates::mayEdit($row, (string) $user->getId(), false)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return new JsonResponse($this->templates->saveDraft((string) $workspace->getId(), (string) $user->getId(), (array) $input));
    }
}
