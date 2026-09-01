<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ExceptionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Luma's public documentation does not define a callback signature protocol.
 * Polling is therefore canonical and this public route remains fail-closed.
 *
 * @see https://docs.lumalabs.ai/docs/image-generation
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/luma/[uuid:id]', method: RequestMethod::POST)]
final class WebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        #[Inject('config.security.provider_webhooks_enabled')]
        private bool $webhooksEnabled = false,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->logger?->warning('Luma webhook rejected', [
            'provider' => 'luma',
            'reason' => $this->webhooksEnabled
                ? 'signature_protocol_unavailable'
                : 'feature_disabled',
            'item_digest' => hash(
                'sha256',
                (string) $request->getAttribute('id'),
            ),
        ]);

        throw new HttpException(
            'Luma callbacks are disabled; provider state is reconciled by polling.',
            StatusCode::SERVICE_UNAVAILABLE,
        );
    }
}
