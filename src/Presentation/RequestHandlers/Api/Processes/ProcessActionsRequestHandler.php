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
        private \Presentation\Services\ActionWording $words,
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
        // The menus speak the reader's language (08/12), the tag keeps the application's own names.
        $locale = (string) ($request->getAttribute('locale')['code'] ?? 'en-US');
        try {
            if ($action !== '') {
                $found = $this->actions->find(['app' => $app, 'action' => $action], $workspace, $user);
                $fields = [];
                foreach ($found['fields'] as $name => $schema) {
                    $fields[] = ['name' => (string) $name, 'description' => mb_substr((string) ($schema['description'] ?? ''), 0, 300),
                        'required' => in_array($name, $found['required'], true)] + ProcessActions::input((array) $schema);
                }
                $said = $this->words->action($workspace, $app, $found['action'], $this->description($app, $found['action'], $workspace, $user), $fields, $locale);

                return new JsonResponse(['data' => ['label' => $said['label'], 'description' => $said['description'],
                    'read_only' => $found['read_only'], 'fields' => $said['fields']]]);
            }

            return new JsonResponse(['data' => $this->words->actions($workspace, $app, $this->actions->actions($app, $workspace, $user), $locale)]);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => __('This application or action cannot be used here.')], StatusCode::UNPROCESSABLE_ENTITY);
        }
    }

    /** What the application says its action does, to word it. */
    private function description(string $app, string $action, WorkspaceEntity $workspace, UserEntity $user): string
    {
        foreach ($this->actions->actions($app, $workspace, $user) as $one) {
            if ($one['action'] === $action) {
                return $one['description'];
            }
        }

        return '';
    }
}
