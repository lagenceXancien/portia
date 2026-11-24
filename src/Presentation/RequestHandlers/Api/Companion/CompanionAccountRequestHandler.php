<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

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

/**
 * The signed-in person's side: confirm or refuse a computer's code, see the linked computers, unlink one.
 */
#[Path('/companion')]
#[Route(path: '/pairings/lookup', method: RequestMethod::GET)]
#[Route(path: '/pairings/decide', method: RequestMethod::POST)]
#[Route(path: '/devices', method: RequestMethod::GET)]
#[Route(path: '/devices/[uuid:id]', method: RequestMethod::DELETE)]
#[Route(path: '/pending', method: RequestMethod::GET)]
#[Route(path: '/actions/[uuid:id]/decide', method: RequestMethod::POST)]
final class CompanionAccountRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private CompanionStore $store)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $path = $request->getUri()->getPath();

        // The Chat's card: what waits for this person's approval on their computer.
        if (str_ends_with($path, '/pending')) {
            return new JsonResponse(['data' => $this->store->awaitingApproval($user)], StatusCode::OK, ['Cache-Control' => 'no-store']);
        }

        if (str_ends_with($path, '/decide') && str_contains($path, '/actions/')) {
            $decided = $this->store->decide($user, (string) $request->getAttribute('id'), ($this->payload($request)['approve'] ?? false) === true);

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
            return new JsonResponse(['data' => $this->store->devicesOf($user)], StatusCode::OK, ['Cache-Control' => 'no-store']);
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
}
