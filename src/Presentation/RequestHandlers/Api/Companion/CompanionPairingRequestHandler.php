<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionStore;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Portia app on a computer asks to be linked, then asks whether the person confirmed its code.
 *
 * No session and no key: the computer has none yet. A pairing only becomes a token once a signed-in person
 * confirmed the code on Portia ({@see CompanionAccountRequestHandler}), and the token goes to whoever holds the
 * pairing's secret, once.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/api/companion/pairings', method: RequestMethod::POST)]
#[Route(path: '/api/companion/pairings/[uuid:id]/token', method: RequestMethod::POST)]
final class CompanionPairingRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CompanionStore $store,
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?bool $isSecure = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];
        $id = $request->getAttribute('id');

        if ($id === null) {
            $pairing = $this->store->createPairing(
                is_string($body['name'] ?? null) ? $body['name'] : '',
                is_string($body['platform'] ?? null) ? $body['platform'] : '',
                is_string($body['version'] ?? null) ? $body['version'] : '',
            );

            return new JsonResponse([
                'id' => $pairing['id'],
                'code' => $pairing['code'],
                'secret' => $pairing['secret'],
                'verify_url' => $this->base($request) . '/app/settings/computers?code=' . rawurlencode($pairing['code']),
                'expires_in' => $pairing['expires_in'],
                'interval' => 3,
            ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        }

        $claim = $this->store->claimPairing((string) $id, is_string($body['secret'] ?? null) ? $body['secret'] : '');
        $status = match ($claim['status']) {
            'approved' => StatusCode::OK,
            'pending' => StatusCode::ACCEPTED,
            default => StatusCode::GONE,
        };

        return new JsonResponse($claim, $status, ['Cache-Control' => 'no-store']);
    }

    private function base(ServerRequestInterface $request): string
    {
        if ($this->domain) {
            return ($this->isSecure ? 'https' : 'http') . '://' . rtrim($this->domain, '/');
        }
        $uri = $request->getUri();

        return $uri->getScheme() . '://' . $uri->getAuthority();
    }
}
