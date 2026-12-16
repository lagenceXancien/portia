<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionReleases;
use Companion\Infrastructure\CompanionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The signed-in person's side: confirm or refuse a computer's code, see the linked computers, unlink one, answer
 * what the computer asks, and learn where the action a parked Chat turn waits for stands.
 */
#[Path('/companion')]
#[Route(path: '/pairings/lookup', method: RequestMethod::GET)]
#[Route(path: '/pairings/decide', method: RequestMethod::POST)]
#[Route(path: '/devices', method: RequestMethod::GET)]
#[Route(path: '/devices/[uuid:id]', method: RequestMethod::DELETE)]
#[Route(path: '/pending', method: RequestMethod::GET)]
#[Route(path: '/actions/[uuid:id]/decide', method: RequestMethod::POST)]
#[Route(path: '/devices/[uuid:id]/activity', method: RequestMethod::GET)]
#[Route(path: '/devices/[uuid:id]/requests', method: RequestMethod::POST)]
#[Route(path: '/requests/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/messages/[uuid:id]/action', method: RequestMethod::GET)]
final class CompanionAccountRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private CompanionStore $store, private CompanionReleases $releases)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $path = $request->getUri()->getPath();
        $id = (string) $request->getAttribute('id');
        $noStore = ['Cache-Control' => 'no-store'];

        if (str_ends_with($path, '/action') && str_contains($path, '/messages/')) {
            return $this->parkedAction($request, $user, $id);
        }

        // The Chat's card: what waits for this person's approval on their computer.
        if (str_ends_with($path, '/pending')) {
            return new JsonResponse(['data' => $this->store->awaitingApproval($user)], StatusCode::OK, $noStore);
        }

        // « My computers »: what the Chat did on one computer lately.
        if (str_ends_with($path, '/activity')) {
            $device = $this->store->deviceOf($user, $id);

            return $device === null
                ? new JsonResponse(['message' => 'Computer not found.'], StatusCode::NOT_FOUND)
                : new JsonResponse(['data' => $this->store->activity($device)], StatusCode::OK, $noStore);
        }

        // Pick a folder, drop a folder or a rule, undo, show: asked from Portia, done by the computer.
        if (str_ends_with($path, '/requests')) {
            $device = $this->store->deviceOf($user, $id);
            $workspace = $request->getAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class);
            $payload = $this->payload($request);
            $action = $device === null || $workspace === null ? null : $this->store->request(
                $device,
                $workspace,
                $user,
                is_string($payload['kind'] ?? null) ? $payload['kind'] : '',
                is_array($payload['params'] ?? null) ? $payload['params'] : [],
            );

            return $action === null
                ? new JsonResponse(['message' => 'This request is not possible.'], StatusCode::UNPROCESSABLE_ENTITY)
                : new JsonResponse(['id' => $action], StatusCode::CREATED, $noStore);
        }

        if (str_contains($path, '/requests/')) {
            $outcome = $this->store->outcomeFor($user, $id);

            return $outcome === null
                ? new JsonResponse(['message' => 'Request not found.'], StatusCode::NOT_FOUND)
                : new JsonResponse($outcome, StatusCode::OK, $noStore);
        }

        if (str_ends_with($path, '/decide') && str_contains($path, '/actions/')) {
            $payload = $this->payload($request);
            // `approve` is what a card loaded before 24/11 evening still sends.
            $decision = is_string($payload['decision'] ?? null)
                ? $payload['decision']
                : (($payload['approve'] ?? false) === true ? 'approved' : 'refused');
            $decided = $this->store->decide($user, $id, $decision);

            return $decided
                ? new JsonResponse(['ok' => true], StatusCode::OK, ['Cache-Control' => 'no-store'])
                : new JsonResponse(['message' => __('This request is no longer waiting for an answer.')], StatusCode::CONFLICT);
        }

        if ($request->getMethod() === 'GET' && str_ends_with($path, '/lookup')) {
            $pairing = $this->store->pendingPairing((string) ($request->getQueryParams()['code'] ?? ''));

            return $pairing === null
                ? new JsonResponse(['message' => __('This code is unknown or has expired. Start again from the Portia app on your computer.')], StatusCode::NOT_FOUND)
                : new JsonResponse($pairing, StatusCode::OK, ['Cache-Control' => 'no-store']);
        }

        if ($request->getMethod() === 'GET') {
            return new JsonResponse($this->devices($user), StatusCode::OK, ['Cache-Control' => 'no-store']);
        }

        if ($request->getMethod() === 'DELETE') {
            $device = $this->store->deviceOf($user, (string) $request->getAttribute('id'));
            if ($device === null) {
                return new JsonResponse(['message' => 'Computer not found.'], StatusCode::NOT_FOUND);
            }
            $this->store->forget($device['id']);

            return new EmptyResponse();
        }

        $payload = $this->payload($request);
        $decided = $this->store->decidePairing(
            is_string($payload['code'] ?? null) ? $payload['code'] : '',
            $user,
            ($payload['approve'] ?? false) === true
        );

        return $decided
            ? new JsonResponse(['ok' => true], StatusCode::OK, ['Cache-Control' => 'no-store'])
            : new JsonResponse(['message' => __('This code is unknown or has expired. Start again from the Portia app on your computer.')], StatusCode::NOT_FOUND);
    }

    /** The Chat: where the action a parked turn waits for stands. Only the person's own, in the request's workspace. */
    private function parkedAction(ServerRequestInterface $request, UserEntity $user, string $messageId): ResponseInterface
    {
        $noStore = ['Cache-Control' => 'no-store'];
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $action = $workspace instanceof WorkspaceEntity ? $this->store->actionOfMessage($user, $workspace, $messageId) : null;

        return $action === null
            ? new JsonResponse(['message' => 'Action not found.'], StatusCode::NOT_FOUND, $noStore)
            : new JsonResponse($action, StatusCode::OK, $noStore);
    }

    /**
     * « My computers »: each computer with its version against the newest one handed out, and whether there is an
     * app to download.
     *
     * @return array{data:list<array<string,mixed>>,download:bool}
     */
    private function devices(UserEntity $user): array
    {
        return [
            'data' => array_map(
                fn (array $device): array => $device + ['up_to_date' => $this->releases->isCurrent($device['platform'], $device['version'])],
                $this->store->devicesOf($user)
            ),
            'download' => $this->releases->installer('windows') !== null,
        ];
    }
}
