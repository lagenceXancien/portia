<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Domain\MissionException;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
/** The workspace owner's positions and who sees which Agent (trou n°3). */
#[Route('/missions/agent-access', RequestMethod::GET)]
#[Route('/missions/agent-access', RequestMethod::POST)]
final class AgentAccessRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentDefinitions $agents) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class); $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new MissionException('workspace_owner_required', 403); }
            $agents = array_map(static fn (array $a): array => ['id' => (string) $a['id'], 'name' => (string) $a['name'], 'usage' => (string) ($a['usage'] ?? '')],
                $this->agents->availableFor($workspace));
            $settings = $request->getMethod() === 'GET'
                ? $this->agents->audience()->settings($workspace)
                : $this->agents->audience()->save($workspace, $user, json_decode(json_encode($request->getParsedBody()), true) ?? [], array_column($agents, 'id'));
            $members = [];
            foreach ([$workspace->getOwner(), ...iterator_to_array($workspace->getUsers(), false)] as $member) {
                $members[(string) $member->getId()] ??= ['id' => (string) $member->getId(), 'email' => (string) $member->getEmail()?->value,
                    'name' => trim($member->getFirstName()->value . ' ' . $member->getLastName()->value),
                    'owner' => $member->getId()->equals($workspace->getOwner()->getId())];
            }
            return new JsonResponse($settings + ['agent_list' => $agents, 'member_list' => array_values($members)], headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $e) { return new JsonResponse(['code' => $e->reason], StatusCode::from($e->httpStatus)); }
    }
}
