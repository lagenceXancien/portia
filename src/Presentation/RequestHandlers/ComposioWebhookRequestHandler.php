<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Composio\Application\ComposioTriggerService;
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
 * Public incoming Composio webhook endpoint (PR C):
 * verifies StandardWebhook signature against `option.composio.webhook_secret` and dispatches
 * the event to the bound process via `ProcessWebhookService::receiveFromTrigger()`.
 *
 *     POST /api/webhooks/composio
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/api/webhooks/composio', method: RequestMethod::POST)]
final class ComposioWebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(private ComposioTriggerService $triggers)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $result = $this->triggers->handleWebhook($request);

        return new JsonResponse(
            $result['body'],
            StatusCode::from($result['http_status']),
            ['Cache-Control' => 'no-store'],
        );
    }
}
