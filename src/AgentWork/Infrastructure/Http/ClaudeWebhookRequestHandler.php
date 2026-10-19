<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Http;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response\JsonResponse;
use Presentation\Validation\StandardWebhook;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
#[Route('/webhooks/claude-agents', RequestMethod::POST)]
final class ClaudeWebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(private MissionStore $store) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $verifier = new StandardWebhook((string) env('AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET', ''));
            $verifier->prevalidateHeaders($request);
            $body = $request->getBody()->read(1048577);
            if (strlen($body) > 1048576) { return new JsonResponse(['error' => 'payload_too_large'], 413); }
            $event = $verifier->verify($request, $body);
            $type = $event->data->type ?? '';
            if (!in_array($type, ['session.status_run_started', 'session.status_idled', 'session.budget_reached', 'session.status_rescheduled', 'session.status_terminated', 'session.thread_created', 'session.thread_idled', 'session.thread_terminated', 'session.outcome_evaluation_ended', 'session.updated', 'session.deleted'], true)) {
                return new JsonResponse(['accepted' => false]);
            }
            if (($event->id ?? '') !== $request->getHeaderLine('webhook-id') || !is_string($event->data->id ?? null)) { throw new \UnexpectedValueException(); }
            $this->store->create('inbox', 'provider', 'provider', Provider::resourceKey(Provider::ANTHROPIC, $event->id),
                ['provider' => Provider::ANTHROPIC, 'type' => $type, 'session_id' => $event->data->id, 'received_at' => time()]);
            return new JsonResponse(['accepted' => true], 202);
        } catch (\UnexpectedValueException|\JsonException) { return new JsonResponse(['error' => 'invalid_signature_or_payload'], 403); }
    }
}
