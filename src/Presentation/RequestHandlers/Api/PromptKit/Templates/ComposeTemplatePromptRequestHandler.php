<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Application\Services\PromptKitPromptAssistantService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/compose-prompt', method: RequestMethod::POST)]
class ComposeTemplatePromptRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private PromptKitPlanService $plans,
        private PromptKitPromptAssistantService $assistant,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'idea' => 'required|string|min:5|max:20000',
            'guided_context' => 'nullable|array',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$this->plans->isEnabled($workspace)) {
            throw new HttpException(
                message: 'PromptKit is not available on the current plan.',
                statusCode: StatusCode::FORBIDDEN
            );
        }

        $payload = $this->getJsonPayload($request);
        $guidedContext = is_array($payload['guided_context'] ?? null)
            ? $payload['guided_context']
            : [];

        try {
            $draft = $this->assistant->generateDraftFromIdea(
                $workspace,
                $user,
                trim((string) ($payload['idea'] ?? '')),
                $guidedContext,
            );
        } catch (Throwable $th) {
            throw new HttpException(
                message: $th->getMessage() ?: 'The prompt assistant could not generate a reusable template right now.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th
            );
        }

        return new JsonResponse([
            'object' => 'promptkit_template_prompt',
            'prompt' => $draft['prompt'] ?? '',
            'suggested_title' => $draft['title'] ?? '',
            'suggested_description' => $draft['description'] ?? '',
        ]);
    }
}
