<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use AgentWork\Application\CrmTrial;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\ViewResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The trial CRM of the workspace (pilot « Nouveau prospect », 14/11): what the Agent wrote in it, read like the
 * agency's prospect tracking sheet; its managers also see the address and key to connect it.
 */
#[Route(path: '/crm-trial', method: RequestMethod::GET)]
class CrmTrialView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private CrmTrial $crm,
        private WorkspaceAccessControl $access,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspaceId = (string) $workspace->getId();
        $connection = null;
        if ($this->access->canManageWorkspace($user, $workspace)) {
            try {
                $connection = ['url' => $this->urls->forPath('/crm-trial/mcp/' . $workspaceId), 'key' => CrmTrial::token($workspaceId)];
            } catch (\RuntimeException) {
                $connection = null;
            }
        }

        return new ViewResponse('/templates/app/crm-trial.twig', [
            'companies' => $this->crm->companies($workspaceId),
            'connection' => $connection,
        ]);
    }
}
