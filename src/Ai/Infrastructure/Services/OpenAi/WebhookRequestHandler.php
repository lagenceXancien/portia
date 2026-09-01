<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/openai', method: RequestMethod::POST)]
final class WebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private OpenAiWebhookVerifier $verifier,
        private OpenAiWebhookDelivery $delivery,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $webhook = $this->verifier->verify($request);
        $this->delivery->deliver($webhook);

        return new EmptyResponse();
    }
}
