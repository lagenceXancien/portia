<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Http;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response\JsonResponse;
use Presentation\Validation\StandardWebhook;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
#[Route('/webhooks/openai-agents', RequestMethod::POST)]
final class AgentsWebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(private MissionStore $store) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $verifier = new StandardWebhook((string) env('AGENT_WORK_WEBHOOK_SECRET', ''));
            $verifier->prevalidateHeaders($request);
            $body = $request->getBody()->read(1048577);
            if (strlen($body) > 1048576) { return new JsonResponse(['error' => 'payload_too_large'], 413); }
            $event = $verifier->verify($request, $body);
            if (!in_array($event->type ?? '', ['agent.session.created', 'agent.session.action_required', 'agent.session.in_progress', 'agent.session.idle', 'agent.session.failed'], true)) { return new JsonResponse(['accepted' => false], 200); }
            $this->store->create('inbox', 'provider', 'provider', $request->getHeaderLine('webhook-id'),
                ['type' => $event->type, 'session_id' => $event->data->id ?? null, 'received_at' => time()]);
            return new JsonResponse(['accepted' => true], 202);
        } catch (\UnexpectedValueException|\JsonException) { return new JsonResponse(['error' => 'invalid_signature_or_payload'], 403); }
    }
}
