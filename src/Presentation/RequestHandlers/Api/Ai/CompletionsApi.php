<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateDocumentCommand;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Generator;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\EventStream\Streamer;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Resources\Api\DocumentResource;
use Presentation\Response\Response;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\ValueObjects\Scope;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/completions/[uuid:id]?', method: RequestMethod::POST)]
class CompletionsApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Streamer $streamer,
        private Validator $validator,
        private PresetAccessControl $presetAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $params = (array) $request->getParsedBody();

        $presetId = $request->getAttribute('id');
        $preset = null;
        if ($presetId) {
            $preset = $this->readPreset((string) $presetId);
            $this->presetAccess->denyUnlessGranted(Permission::PRESET_USE, $user, $preset);

            $config = $ws->getSubscription()?->getPlan()->getConfig();
            if (
                $preset->getScope() === Scope::SYSTEM
                && $config
                && $config->presets !== null
                && !in_array((string) $preset->getId()->getValue(), $config->presets, true)
            ) {
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }
        }

        $cmd = new GenerateDocumentCommand(
            $ws,
            $user,
            $ws->getSubscription() ? $ws->getSubscription()->getPlan()->getConfig()->writer->model : 'gpt-3.5-turbo',
            $preset ?? $params['query'] ?? ''
        );

        $cmd->setSourceId($params['source_id'] ?? null);
        $cmd->setWorkFolder($params['work_folder_id'] ?? null);
        $cmd->params = $params;

        /** @var Generator<int,TextDeltaPart,null,DocumentEntity> */
        $generator = $this->dispatcher->dispatch($cmd);

        $resp = (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')

            // Disable buffering for nginx servers to allow for streaming
            // This is required for the event stream to work
            ->withHeader('X-Accel-Buffering', 'no');

        $stream = new CallbackStream(
            $this->callback(...),
            $generator
        );

        return $resp->withBody($stream);
    }

    private function callback(Generator $generator)
    {
        $this->streamer->stream($generator);

        try {
            /** @var DocumentEntity */
            $doc = $generator->getReturn();
        } catch (Throwable) {
            return;
        }

        $this->streamer->sendEvent('document', new DocumentResource($doc));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'work_folder_id' => 'sometimes|uuid',
        ]);
    }

    private function readPreset(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
    }
}
