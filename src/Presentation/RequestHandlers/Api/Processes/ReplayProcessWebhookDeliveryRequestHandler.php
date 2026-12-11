<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Replays a failed (or queued) process webhook delivery, optionally with edited launch answers (PR A). */
#[Route(path: '/[uuid:id]/webhook/deliveries/[uuid:deliveryId]/replay', method: RequestMethod::POST)]
final class ReplayProcessWebhookDeliveryRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private ProcessWebhookService $webhooks,
        private AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspaceId = (string) $workspace->getId();
        $processId = (string) $request->getAttribute('id');
        $deliveryId = (string) $request->getAttribute('deliveryId');

        $row = $this->templates->get($processId, $workspaceId, true);
        if (!ProcessTemplates::mayEdit($row, (string) $user->getId(), $this->audience->makesProcesses($workspace, $user))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $body = $this->payload($request);
        if ($body === []) {
            $raw = trim((string) $request->getBody());
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpException(statusCode: StatusCode::UNPROCESSABLE_ENTITY);
                }
                $body = $decoded;
            }
        }
        $overrideAnswers = is_array($body['answers'] ?? null) ? $body['answers'] : null;

        try {
            $replayed = $this->webhooks->replay($processId, $workspaceId, $deliveryId, $user, $overrideAnswers);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason], StatusCode::from($error->httpStatus), ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse($replayed, StatusCode::OK, ['Cache-Control' => 'no-store']);
    }
}
