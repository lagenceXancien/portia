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
use Presentation\Services\ProcessRuns;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A process started by a program (08/12), as n8n's webhook: a form, a site, another tool. No session: the
 * process's key is the only proof, and it opens nothing else.
 *
 *     POST /api/processes/{id}/call
 *     Authorization: Bearer awp_…
 *     {"answers": {"Nom du prospect": "Hôtel Lagune", "E-mail": "contact@lagune.test"}}
 */
#[Middleware(ExceptionMiddleware::class)]
// Recette 08/12: a missing answer was said in English; the caller's Accept-Language now counts.
#[Middleware(LocaleMiddleware::class)]
#[Route(path: '/api/processes/[uuid:processId]/call', method: RequestMethod::POST)]
final class ProcessCallRequestHandler implements RequestHandlerInterface
{
    public function __construct(private ProcessRuns $runs)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Cache-Control' => 'no-store'];
        $token = preg_match('/\ABearer[ \t]+(\S+)\z/Di', $request->getHeaderLine('Authorization'), $match) === 1 ? $match[1] : '';
        $raw = trim((string) $request->getBody());
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($body) || !is_array($body['answers'] ?? [])) {
            return new JsonResponse(['code' => 'invalid_json_body'], StatusCode::UNPROCESSABLE_ENTITY, $headers);
        }
        $answers = array_map('strval', array_filter((array) ($body['answers'] ?? []), 'is_scalar'));

        try {
            $run = $this->runs->called((string) $request->getAttribute('processId'), $token, $answers);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason], StatusCode::from($error->httpStatus), $headers);
        } catch (ValidationException $error) {
            // An answer missing or not one of its choices: said, so the form can say it too.
            return new JsonResponse(['code' => 'invalid_answers', 'message' => $error->getMessage()], StatusCode::UNPROCESSABLE_ENTITY, $headers);
        }

        return new JsonResponse(['run_id' => $run['id'], 'status' => 'started'], StatusCode::ACCEPTED, $headers);
    }
}
