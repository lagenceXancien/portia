<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateCompositionCommand;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\CompositionResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/compositions', method: RequestMethod::POST)]
class CompositionsApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->validateRequest($request);

        $payload = $request->getParsedBody();

        $cmd = new GenerateCompositionCommand(
            $ws,
            $user,
            $payload->model
        );

        foreach ($this->requestParams($payload) as $key => $value) {
            $cmd->param($key, $value);
        }

        try {
            /** @var CompositionEntity[] */
            $compositions = $this->dispatcher->dispatch($cmd);
        } catch (InsufficientCreditsException $th) {
            throw new HttpException(
                'Insufficient credits',
                StatusCode::FORBIDDEN
            );
        } catch (ModelNotAccessibleException $th) {
            throw new HttpException(
                $th->getMessage(),
                StatusCode::FORBIDDEN,
                previous: $th
            );
        } catch (ApiException $th) {
            throw new UnprocessableEntityException(
                $th->getMessage(),
                previous: $th
            );
        }

        $data = [];
        foreach ($compositions as $composition) {
            $data[] = new CompositionResource($composition);
        }

        return new JsonResponse($data);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'model' => 'required|string',
            'prompt' => 'string',
            'tags' => 'string',
            'instrumental' => 'boolean',
            'duration' => 'integer',
            'music_length_ms' => 'integer',
            'style' => 'string',
            'negative_prompt' => 'string',
            'seed' => 'integer',
            'output_format' => 'string',
            'force_instrumental' => 'boolean',
            'respect_sections_durations' => 'boolean',
            'duration_seconds' => 'numeric',
            'prompt_influence' => 'numeric',
            'loop' => 'boolean',
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function requestParams(object $payload): array
    {
        $params = [];

        foreach (get_object_vars($payload) as $key => $value) {
            if ($key === 'model') {
                continue;
            }

            $params[$key] = $value;
        }

        return $params;
    }
}
