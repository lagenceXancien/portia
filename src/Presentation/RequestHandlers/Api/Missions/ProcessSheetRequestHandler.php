<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\ProcessSheet;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Makes the process the chat wrote (lot 1, 15/11): its missing Agents, its method, then the process itself.
 * Only the owner of a shared workspace, who alone makes its Agents and draws its processes.
 */
#[Route('/missions/process-sheet', RequestMethod::POST)]
#[Route('/missions/process-sheet/made', RequestMethod::POST)]
#[Route('/missions/process-sheet/offer', RequestMethod::GET)]
#[Route('/missions/process-sheet/offer/[uuid:missionId]', RequestMethod::POST)]
final class ProcessSheetRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private ProcessSheet $sheets,
        private \Presentation\Services\ActionWording $words,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            return new JsonResponse(['code' => 'authentication_required'], StatusCode::UNAUTHORIZED);
        }
        if (!$workspace->isShared() || !$workspace->getOwner()->getId()->equals($user->getId())) {
            // Asked by every Chat home: for someone who makes no process there is no offer, which is not an error (13/12).
            if ($request->getMethod() === 'GET') {
                return new JsonResponse(['offer' => null]);
            }
            return new JsonResponse(['code' => 'forbidden'], StatusCode::FORBIDDEN);
        }
        // « Automatique la prochaine fois » (lot 6, 16/11): the work just done, offered as a process once.
        $missionId = $request->getAttribute('missionId');
        if (is_string($missionId) && $missionId !== '') {
            $this->sheets->answered($workspace, $user, $missionId);

            return new JsonResponse(['answered' => true]);
        }
        if ($request->getMethod() === 'GET') {
            $offer = $this->sheets->offer($workspace, $user);
            // Said for a person (08/12): « composio__outlook_create_draft » read on the Chat's home.
            if ($offer !== null) {
                $offer['did'] = $this->words->done($workspace, $offer['did'], (string) ($request->getAttribute('locale')['code'] ?? 'en-US'));
            }

            return new JsonResponse(['offer' => $offer]);
        }
        $input = json_decode((string) json_encode($request->getParsedBody()), true) ?? [];
        $sheet = is_array($input['sheet'] ?? null) ? $input['sheet'] : $input;
        // Opened again (a reload): what it already made, so it is not made twice.
        if (str_ends_with($request->getUri()->getPath(), '/made')) {
            return new JsonResponse(['made' => $this->sheets->made($workspace, $sheet)]);
        }
        $key = $request->getHeaderLine('Idempotency-Key');
        try {
            $made = $this->sheets->create($user, $workspace, $sheet,
                $key !== '' ? $key : bin2hex(random_bytes(16)));
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['code' => 'process_sheet_incomplete', 'message' => __('The process needs a name and at least one step.')], StatusCode::UNPROCESSABLE_ENTITY);
        } catch (MissionException $error) {
            $message = $error->reason === 'agent_cap_reached'
                ? __('Your plan allows no more Agents. Reuse one of yours in the process, or remove one.')
                : __('An Agent of the process could not be made. Try again.');

            return new JsonResponse(['code' => $error->reason, 'message' => $message], StatusCode::UNPROCESSABLE_ENTITY);
        } catch (Throwable $error) {
            error_log('process sheet: ' . $error->getMessage());

            return new JsonResponse(['code' => 'process_sheet_failed', 'message' => __('The process could not be made. Try again.')], StatusCode::UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['made' => $made]);
    }
}
