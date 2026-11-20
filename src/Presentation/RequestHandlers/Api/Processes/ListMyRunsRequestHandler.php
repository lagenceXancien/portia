<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Chat's home (lot 11.3 of « Projets », screen 20): the workflows under way that concern me, each with its
 * project, whether it waits for me and the conversation it was launched from; and two to launch, as suggestions.
 */
#[Route(path: '/runs/mine', method: RequestMethod::GET)]
final class ListMyRunsRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private ProcessTemplates $templates,
        private WorkFolderRepositoryInterface $folders,
        private \AgentWork\Application\AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $me = (string) $user->getId();
        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        $runs = [];
        foreach ($this->runs->mine((string) $workspace->getId(), $me) as $run) {
            try {
                $folder = $this->folders->ofId(new Id((string) $run['payload']['folder_id']));
            } catch (Throwable) {
                continue;
            }
            // Only the projects I can still read.
            if ($folder->isTrashed() || !$access->isGranted(Permission::WORK_FOLDER_READ, $user, $folder)) {
                continue;
            }
            $runs[] = $this->runs->view($run) + [
                'project' => ['id' => (string) $folder->getId(), 'name' => $folder->getName()],
                'waits_for_me' => ProcessRuns::waitsFor($run, $me),
                // The client's answer waits for whoever launched (08/11): noted from the Chat.
                'client_waiting' => $run['status'] === 'active' && ($run['payload']['launcher_id'] ?? '') === $me
                    && self::clientStepUnderWay($run),
            ];
        }
        $suggested = array_map(
            static fn (array $process): array => ['id' => $process['id'], 'name' => $process['name']],
            // Only those I may launch (20/11): a suggestion I could not follow would be a dead end.
            array_slice(array_values(array_filter(
                $this->templates->all((string) $workspace->getId()),
                fn (array $process): bool => $this->runs->mayOffer($process, $workspace, $user),
            )), 0, 2),
        );

        return new JsonResponse([
            'me' => $me, 'runs' => $runs, 'suggested' => $suggested,
            'makes_processes' => $workspace->isShared() && $this->audience->makesProcesses($workspace, $user),
        ]);
    }

    private static function clientStepUnderWay(array $run): bool
    {
        foreach ((array) ($run['payload']['steps'] ?? []) as $nodeId => $step) {
            if (($step['status'] ?? '') === 'active' && ($run['payload']['nodes'][$nodeId]['type'] ?? '') === 'client') {
                return true;
            }
        }

        return false;
    }
}
