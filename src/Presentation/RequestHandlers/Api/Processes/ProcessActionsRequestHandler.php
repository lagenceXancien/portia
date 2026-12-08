<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessActions;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The menus of an « Action » block (08/12): the applications this person connected, then the actions of one,
 * then the fields of one action. `?app=` and `?action=` narrow it down.
 */
#[Route(path: '/actions', method: RequestMethod::GET)]
final class ProcessActionsRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessActions $actions,
        private \AgentWork\Application\AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        if (!$this->audience->makesProcesses($workspace, $user)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $query = $request->getQueryParams();
        $app = trim((string) ($query['app'] ?? ''));
        if ($app === '') {
            return new JsonResponse(['data' => $this->actions->apps($workspace, $user)]);
        }
        $action = trim((string) ($query['action'] ?? ''));
        try {
            if ($action !== '') {
                $found = $this->actions->find(['app' => $app, 'action' => $action], $workspace, $user);
                $fields = [];
                foreach ($found['fields'] as $name => $schema) {
                    $fields[] = ['name' => (string) $name, 'description' => mb_substr((string) ($schema['description'] ?? ''), 0, 300),
                        'required' => in_array($name, $found['required'], true)];
                }

                return new JsonResponse(['data' => ['label' => $found['label'], 'read_only' => $found['read_only'], 'fields' => $fields]]);
            }
            return new JsonResponse(['data' => $this->actions->actions($app, $workspace, $user)]);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => __('This application or action cannot be used here.')], StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
