<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Takes back what an invitation promised on this project or folder (« Projets », 18/11). The workspace invitation
 * itself stays: the person may still join the workspace, without this access.
 */
#[Route(path: '/[:resource_type]/[uuid:resource_id]/invitations/[uuid:invitation_id]', method: RequestMethod::DELETE)]
final class WithdrawResourceInvitationRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private WorkspaceAccessControl $workspaces,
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
        $workspace = $descriptor->workspace ?? throw new NotFoundException();
        if (!$this->workspaces->canManageWorkspace($user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        try {
            $invitation = $workspace->getInvitationById(new Id((string) $request->getAttribute('invitation_id')));
        } catch (\Throwable $error) {
            throw new NotFoundException(previous: $error);
        }
        $invitation->withdrawAccess($type->value, (string) $descriptor->id);
        $this->em->flush();

        return new JsonResponse(['object' => 'resource_invitation', 'id' => (string) $invitation->getId()->getValue(), 'withdrawn' => true]);
    }
}
