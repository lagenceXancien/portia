<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Application\Commands\InviteMemberCommand;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Exceptions\MemberAlreadyJoinedException;
use Workspace\Domain\Exceptions\PersonalWorkspaceMembersException;
use Workspace\Domain\Exceptions\WorkspacePlanRequiredException;

/**
 * « Partager » for someone outside the workspace (« Projets », 18/11): they are invited to the workspace, and the
 * invitation promises the project or the folder, granted when they join (Access\Infrastructure\Listeners\
 * GrantInvitedAccess). Who shares it must also be able to invite to the workspace: its owner or a manager.
 */
#[Route(path: '/[:resource_type]/[uuid:resource_id]/invitations', method: RequestMethod::POST)]
final class InviteResourceAccessRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private WorkspaceAccessControl $workspaces,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$user, , $type, $descriptor] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::SHARE,
        );
        $workspace = $descriptor->workspace;
        if ($type !== ResourceType::WORK_FOLDER || $workspace === null) {
            throw new ValidationException(__('Only a project or a folder takes someone from outside the workspace.'), 'resource_type');
        }
        if (!$this->workspaces->canManageWorkspace($user, $workspace)) {
            throw new HttpException(
                message: __('Only the workspace’s owner and managers can invite someone to it.'),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'workspace_manage_required',
            );
        }
        $payload = (array) $request->getParsedBody();
        $email = mb_strtolower(trim((string) ($payload['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException(__('Enter a valid e-mail address.'), 'email');
        }
        $role = $this->roleFromRequest($request);

        try {
            /** @var WorkspaceInvitationEntity $invitation */
            $invitation = $this->dispatcher->dispatch(new InviteMemberCommand((string) $workspace->getId(), $email));
        } catch (MemberAlreadyJoinedException $error) {
            throw new ValidationException(__('This person is already in the workspace: choose them in the list.'), 'email', previous: $error);
        } catch (PersonalWorkspaceMembersException $error) {
            throw new HttpException(
                message: __('A personal workspace has no other members: share from a shared workspace.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $error,
                errorCode: 'personal_workspace_members',
            );
        } catch (WorkspacePlanRequiredException $error) {
            throw new HttpException(
                message: __('The workspace needs a plan before anyone can be invited to it.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $error,
                errorCode: 'workspace_plan_required',
            );
        }
        $invitation->promiseAccess($type->value, (string) $descriptor->id, $role->value, (string) $user->getId());
        $this->em->flush();

        return new JsonResponse([
            'object' => 'resource_invitation',
            'id' => (string) $invitation->getId()->getValue(),
            'email' => $email,
            'role' => strtoupper($role->value),
        ]);
    }
}
