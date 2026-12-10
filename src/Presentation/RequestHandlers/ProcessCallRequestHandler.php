<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Middlewares\LocaleMiddleware;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessWebhookService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Universal incoming HTTP webhook for a process (PR A):
 * accepts any JSON payload (backward-compatible with legacy `{"answers": {...}}`), verifies Bearer / header / query key
 * or HMAC signature (`StandardWebhook` / `X-Hub-Signature-256`), deduplicates retries, absorbs bursts into a durable
 * queue without dropping calls, supports test capture mode, and records every delivery for inspection and replay.
 *
 *     POST /api/processes/{processId}/call
 */
#[Middleware(ExceptionMiddleware::class)]
// Recette 08/12: a missing answer was said in English; the caller's Accept-Language now counts.
#[Middleware(LocaleMiddleware::class)]
#[Route(path: '/api/processes/[uuid:processId]/call', method: RequestMethod::POST)]
final class ProcessCallRequestHandler implements RequestHandlerInterface
{
    public function __construct(private ProcessWebhookService $webhooks)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Cache-Control' => 'no-store'];

        try {
            $result = $this->webhooks->receive((string) $request->getAttribute('processId'), $request);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason], StatusCode::from($error->httpStatus), $headers);
        }

        return new JsonResponse($result['body'], StatusCode::from($result['http_status']), $headers);
    }
}
