<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\GenerationInProgressException;
use Ai\Domain\Exceptions\MessageNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Generator;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\EventStream\Streamer;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ramsey\Uuid\Uuid;

#[Route(path: '/[uuid:cid]/messages', method: RequestMethod::POST)]
class MessageApi extends ConversationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private AssistantAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private Streamer $streamer,
        private LibraryItemRepositoryInterface $libraryItems,
        private ?GenerationRunService $generationRuns = null,
        private ?LibraryItemAccessControl $libraryAccess = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $conversation = $this->getConversation(
            (string) $request->getAttribute('cid'),
            $ws,
            $user
        );

        $payload = $request->getParsedBody();

        $cmd = new GenerateMessageCommand(
            $ws,
            $user,
            $conversation,
            $payload->model
        );

        $content = property_exists($payload, 'content')
            ? trim((string) $payload->content)
            : '';

        if ($content !== '') {
            $cmd->setPrompt($payload->content);
        }

        if (property_exists($payload, 'quote')) {
            $cmd->setQuote($payload->quote);
        }

        if (property_exists($payload, 'reasoning')) {
            $reasoning = $payload->reasoning;
            $formBoolean = is_string($reasoning)
                ? strtolower(trim($reasoning))
                : null;

            if (is_bool($reasoning)) {
                $cmd->setReasoning($reasoning);
            } elseif (in_array($formBoolean, ['true', 'false'], true)) {
                $cmd->setReasoning($formBoolean === 'true');
            } else {
                $effort = Effort::tryFrom((string) $reasoning);
                if ($effort === null) {
                    throw new ValidationException('Niveau de raisonnement invalide.', 'reasoning');
                }
                $cmd->setReasoning($effort);
            }
        }

        if (property_exists($payload, 'assistant_id')) {
            $this->ac->denyUnlessGranted(
                Permission::ASSISTANT_USE,
                $user,
                $payload->assistant_id
            );

            $cmd->setAssistant($payload->assistant_id);
        }

        if (property_exists($payload, 'parent_id')) {
            $cmd->setParent($payload->parent_id);

            if (!property_exists($payload, 'assistant_id')) {
                try {
                    $parent = $conversation->findMessage(new Id(
                        (string) $payload->parent_id
                    ));
                } catch (MessageNotFoundException $error) {
                    throw new NotFoundException(previous: $error);
                }

                if ($parent->getRole() === MessageRole::ASSISTANT) {
                    $parent = $parent->getParent();
                }

                $inheritedAssistant = $parent?->getAssistant();
                if ($inheritedAssistant !== null) {
                    $this->ac->denyUnlessGranted(
                        Permission::ASSISTANT_USE,
                        $user,
                        $inheritedAssistant
                    );
                }
            }
        }

        if (property_exists($payload, 'work_folder_id') && $payload->work_folder_id) {
            $cmd->setWorkFolder($payload->work_folder_id);
        }

        /** @var UploadedFileInterface[] */
        $files = $request->getUploadedFiles()['files'] ?? [];
        if (count($files) > 10) {
            throw new ValidationException('Un maximum de 10 fichiers est autorisé.', 'files');
        }
        $cmd->files = $files;

        /** @var UploadedFileInterface */
        $recording = $request->getUploadedFiles()['recording'] ?? null;

        if ($recording) {
            $cmd->recording = $recording;
        }

        if (!$cmd->prompt && !$cmd->parent && !$cmd->recording) {
            throw new ValidationException(
                'Saisissez un message ou enregistrez un audio avant d’envoyer.',
                'content'
            );
        }

        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key'));
        if ($idempotencyKey === '') {
            $idempotencyKey = Uuid::uuid7()->toString();
        } elseif (!Uuid::isValid($idempotencyKey)) {
            throw new ValidationException(
                'La clé d’idempotence doit être un UUID valide.',
                'Idempotency-Key'
            );
        }

        $runId = $idempotencyKey;
        if ($this->generationRuns !== null) {
            try {
                $run = $this->generationRuns->start(
                    $conversation,
                    $ws,
                    $user,
                    $idempotencyKey
                );
            } catch (GenerationInProgressException $th) {
                throw new HttpException(
                    'Une génération est déjà en cours pour cette conversation.',
                    StatusCode::CONFLICT,
                    previous: $th,
                    errorCode: 'generation_in_progress'
                );
            }

            $runId = $run->id;
            $cmd->setGenerationRun(
                $run->id,
                $idempotencyKey,
                $run->status,
                $run->messageId
            );
        } else {
            $cmd->idempotencyKey = $idempotencyKey;
        }

        /** @var Generator<int,StreamPartInterface|MessageEntity> */
        $generator = $this->dispatcher->dispatch($cmd);

        $resp = (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')

            // Disable buffering for nginx servers to allow for streaming
            // This is required for the event stream to work
            ->withHeader('X-Accel-Buffering', 'no')
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->withHeader('X-Generation-Run-Id', $runId);

        $stream = new CallbackStream(
            $this->callback(...),
            $generator
        );

        return $resp->withBody($stream);
    }

    private function getConversation(
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ConversationEntity {
        try {
            $item = $this->libraryItems->ofId(new Id($id));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'cid');
        }

        if (
            !$item instanceof ConversationEntity
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'cid');
        }

        try {
            ($this->libraryAccess ??= new LibraryItemAccessControl($this->dispatcher))
                ->denyUnlessGranted(
                    Permission::LIBRARY_ITEM_READ,
                    $user,
                    $item
                );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'cid');
        }

        if ($item->hasMeta('coach_runtime')) {
            throw new HttpException('Cette conversation est réservée au Coach.', StatusCode::FORBIDDEN);
        }

        return $item;
    }

    /**
     * @param Generator<int,StreamPartInterface|MessageEntity> $generator
     */
    private function callback(Generator $generator)
    {
        $this->streamer->stream($generator);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'model' => 'required|string',
            'content' => 'sometimes|string',
            'quote' => 'sometimes|string',
            'reasoning' => 'sometimes',
            'assistant_id' => 'sometimes|uuid',
            'parent_id' => 'sometimes|uuid',
            'work_folder_id' => 'sometimes|uuid',
            'files' => 'sometimes|array',
            'files.*' => 'uploaded_file',
            'recording' => 'sometimes|uploaded_file',
        ]);
    }
}
