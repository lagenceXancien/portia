<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\AgentApiKeys;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The workspace's API keys for its Agents (verrou 3, 07/12): only its owner sees, adds or removes them, and nobody
 * ever reads a key back — the list shows its last four characters.
 */
#[Route('/missions/api-keys', RequestMethod::GET)]
#[Route('/missions/api-keys', RequestMethod::POST)]
#[Route('/missions/api-keys/[uuid:keyId]', RequestMethod::DELETE)]
final class AgentApiKeysRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentApiKeys $keys)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            return new JsonResponse(['code' => 'authentication_required'], StatusCode::UNAUTHORIZED);
        }
        if ((string) $workspace->getOwner()->getId() !== (string) $user->getId()) {
            return new JsonResponse(['code' => 'workspace_owner_required', 'message' => __('Only the owner of the workspace manages its API keys.')], StatusCode::FORBIDDEN);
        }
        $ws = (string) $workspace->getId();
        try {
            if ($request->getMethod() === 'POST') {
                $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
                $this->keys->add($ws, (string) $user->getId(), is_array($input) ? $input : [], (string) ($input['secret'] ?? ''));
            }
            if ($request->getMethod() === 'DELETE') {
                $this->keys->remove($ws, (string) $request->getAttribute('keyId'));
            }
        } catch (\InvalidArgumentException $refused) {
            return new JsonResponse(['code' => 'api_key_invalid', 'message' => $refused->getMessage()], StatusCode::UNPROCESSABLE_ENTITY);
        } catch (MissionException) {
            return new JsonResponse(['code' => 'api_key_not_found'], StatusCode::NOT_FOUND);
        }

        return new JsonResponse(['keys' => $this->keys->list($ws)]);
    }
}
