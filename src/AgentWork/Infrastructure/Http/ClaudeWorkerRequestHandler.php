<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Http;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\WorkerBridge;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
#[Route('/agent-work/worker/[:sessionId]/manifest', RequestMethod::GET)]
#[Route('/agent-work/worker/[:sessionId]/inputs/[uuid:inputId]', RequestMethod::GET)]
#[Route('/agent-work/worker/[:sessionId]/[outputs|completed|purged|started:workerAction]', RequestMethod::POST)]
final class ClaudeWorkerRequestHandler implements RequestHandlerInterface
{
    public function __construct(private WorkerBridge $bridge) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $header = $request->getHeaderLine('Authorization');
            $mission = $this->bridge->authorize((string) $request->getAttribute('sessionId'), str_starts_with($header, 'Bearer ') ? substr($header, 7) : '');
            if ($id = $request->getAttribute('inputId')) {
                $response = new Response(); $response->getBody()->write($this->bridge->input($mission, $id));
                return $response->withHeader('Content-Type', 'application/octet-stream')->withHeader('Cache-Control', 'no-store');
            }
            if ($request->getMethod() === 'GET') { return new JsonResponse($this->bridge->manifest($mission), headers: ['Cache-Control' => 'no-store']); }
            $bytes = $request->getBody()->read(71000001);
            if (strlen($bytes) > 71000000) { return new JsonResponse(['error' => 'payload_too_large'], 413); }
            $input = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
            if ($request->getAttribute('workerAction') === 'started') { return new JsonResponse($this->bridge->started($mission, $input)); }
            if ($request->getAttribute('workerAction') === 'purged') { return new JsonResponse($this->bridge->purged($mission, $input)); }
            return new JsonResponse($request->getAttribute('workerAction') === 'completed' ? $this->bridge->completed($mission, $input) : $this->bridge->output($mission, $input));
        } catch (MissionException $e) { return new JsonResponse(['error' => $e->reason], $e->httpStatus); }
        catch (\JsonException) { return new JsonResponse(['error' => 'invalid_payload'], 422); }
    }
}
