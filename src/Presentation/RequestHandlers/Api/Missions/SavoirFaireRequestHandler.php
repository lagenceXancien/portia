<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\SavoirFaire;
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
 * The savoir-faire of a workspace (lot 7, 15/11): the ones this person may read, and a new one made from the
 * sheet the chat wrote. Any member makes them; changing or deleting one is the document's own business.
 */
#[Route('/missions/savoir-faire', RequestMethod::GET)]
#[Route('/missions/savoir-faire', RequestMethod::POST)]
final class SavoirFaireRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private SavoirFaire $savoirFaire)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            return new JsonResponse(['code' => 'authentication_required'], StatusCode::UNAUTHORIZED);
        }
        $made = null;
        if ($request->getMethod() === 'POST') {
            $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
            try {
                $made = $this->savoirFaire->create($user, $workspace, is_array($input['sheet'] ?? null) ? $input['sheet'] : $input);
            } catch (\InvalidArgumentException) {
                return new JsonResponse(['code' => 'savoir_faire_incomplete', 'message' => __('Give the savoir-faire a name and its steps.')], StatusCode::UNPROCESSABLE_ENTITY);
            }
        }

        return new JsonResponse(['savoir_faire' => $this->savoirFaire->readableBy($user, $workspace)]
            + ($made === null ? [] : ['made' => ['id' => (string) $made->getId(), 'name' => (string) $made->getTitle()->value]]));
    }
}
