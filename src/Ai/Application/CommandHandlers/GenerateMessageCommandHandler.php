<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Application\Services\StreamPartAssembler;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Call;
use Ai\Domain\ValueObjects\CallResult;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\GenerationPhase;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\ReasoningToken;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Ai\Domain\ValueObjects\Stream\FinishPart;
use Ai\Domain\ValueObjects\Stream\LibraryItemPart;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use ArithmeticError;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Exceptions\UsageLimitException;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Easy\Container\Attributes\Inject;
use DivisionByZeroError;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use GdImage;
use Generator;
use InvalidArgumentException;
use kornrunner\Blurhash\Blurhash as BlurhashHelper;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\FilesystemException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\ValidatedUpload;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateMessageCommandHandler
{
    private const MAX_CHAT_UPLOAD_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private EntityManagerInterface $em,
        private UserRepositoryInterface $userRepo,
        private WorkspaceRepositoryInterface $wsRepo,
        private LibraryItemRepositoryInterface $repo,
        private AssistantRepositoryInterface $aRepo,
        private WorkFolderRepositoryInterface $workFolders,
        private StreamFactoryInterface $streamFactory,
        private AiServiceFactoryInterface $factory,
        private EventDispatcherInterface $dispatcher,
        private CdnInterface $cdn,
        private DocumentReader $reader,
        private VectorStoreInterface $store,
        private WorkspaceModelAccessService $modelAccess,
        private ?StreamPartAssembler $assembler = null,
        private ?BillingService $billing = null,
        private ?LoggerInterface $logger = null,
        private ?GenerationRunService $generationRuns = null,
        private ?CreditReservationService $reservations = null,
        private ?\Ai\Infrastructure\Services\CostCalculator $costCalculator = null,
        private ?PrivateStorageInterface $privateStorage = null,
        private ?UploadPolicy $uploadPolicy = null,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        #[Inject('option.billing.charge_for_dictation')]
        private bool $chargeForDictation = true,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?LibraryItemReadPolicy $libraryReadPolicy = null,
    ) {
    }

    /**
     * @return Generator<int,StreamPartInterface|Chunk|MessageEntity>
     * @throws WorkspaceNotFoundException
     * @throws UserNotFoundException
     * @throws LibraryItemNotFoundException
     * @throws InsufficientCreditsException
     */
    public function handle(GenerateMessageCommand $cmd): Generator
    {
        $this->assertConversationIsReadable($cmd);

        $runId = $cmd->generationRunId
            ?? $cmd->idempotencyKey
            ?? (string) new Id();
        $conversationId = $cmd->conversation instanceof ConversationEntity
            ? (string) $cmd->conversation->getId()
            : (string) $cmd->conversation;
        $hasDurableRun = $cmd->generationRunId !== null
            && $this->generationRuns !== null;
        $terminal = false;

        try {
            if (
                $cmd->generationRunStatus === 'completed'
                && $cmd->completedMessageId !== null
            ) {
                $conversation = $cmd->conversation instanceof ConversationEntity
                    ? $cmd->conversation
                    : $this->repo->ofId($cmd->conversation);

                if (!$conversation instanceof ConversationEntity) {
                    throw new LibraryItemNotFoundException($cmd->conversation);
                }

                $message = $conversation->findMessage(new Id($cmd->completedMessageId));
                yield $message;
                $terminal = true;
                yield new FinishPart(
                    'completed',
                    $runId,
                    $conversationId,
                    (string) $message->getId(),
                    true
                );
                return;
            }

            if (in_array($cmd->generationRunStatus, ['failed', 'cancelled'], true)) {
                $status = $cmd->generationRunStatus;
                $persisted = false;
                if ($cmd->completedMessageId !== null) {
                    $conversation = $cmd->conversation instanceof ConversationEntity
                        ? $cmd->conversation
                        : $this->repo->ofId($cmd->conversation);
                    if ($conversation instanceof ConversationEntity) {
                        yield $conversation->findMessage(
                            new Id($cmd->completedMessageId)
                        );
                        $persisted = true;
                    }
                }
                $terminal = true;
                yield (new ErrorPart(
                    $status === 'cancelled'
                        ? 'La génération précédente a été annulée.'
                        : 'La génération précédente a échoué.'
                ))
                    ->withAttribute(
                        'code',
                        $status === 'cancelled'
                            ? 'generation_cancelled'
                            : 'generation_failed'
                    )
                    ->withAttribute('retryable', true);
                yield new FinishPart(
                    $status,
                    $runId,
                    $conversationId,
                    $cmd->completedMessageId,
                    $persisted
                );
                return;
            }

            /** @var MessageEntity $message */
            $message = yield from $this->generate($cmd, $runId);
            if ($hasDurableRun) {
                $this->generationRuns->complete($runId, $message);
            }
            $terminal = true;

            yield new FinishPart(
                'completed',
                $runId,
                $conversationId,
                (string) $message->getId(),
                true
            );
        } catch (GenerationCancelledException $th) {
            if (!$hasDurableRun) {
                throw $th;
            }

            $this->persistPartialFailure(
                $cmd,
                'La réponse a été interrompue avant sa fin.'
            );
            $this->generationRuns->cancel($runId, $cmd->partialMessageId);
            $terminal = true;
            $this->logger?->info('Chat generation cancelled after disconnect.', [
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'workspace_id' => $cmd->workspace instanceof WorkspaceEntity
                    ? (string) $cmd->workspace->getId()
                    : (string) $cmd->workspace,
                'model' => $cmd->model->value,
                'route' => '/api/ai/conversations/' . $conversationId . '/messages',
            ]);

            yield new FinishPart(
                'cancelled',
                $runId,
                $conversationId,
                $cmd->partialMessageId,
                $cmd->partialMessageId !== null
            );
        } catch (Throwable $th) {
            if (!$hasDurableRun) {
                throw $th;
            }

            $this->persistPartialFailure(
                $cmd,
                'La génération a échoué. Veuillez réessayer.'
            );
            $this->generationRuns->fail($runId, $cmd->partialMessageId);
            $terminal = true;
            $this->logger?->error('Chat generation failed.', [
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'workspace_id' => $cmd->workspace instanceof WorkspaceEntity
                    ? (string) $cmd->workspace->getId()
                    : (string) $cmd->workspace,
                'provider' => explode('/', $cmd->model->value, 2)[0],
                'model' => $cmd->model->value,
                'route' => '/api/ai/conversations/' . $conversationId . '/messages',
                'exception' => $th,
            ]);

            $billingRejected = $th instanceof InsufficientCreditsException
                || $th instanceof UsageLimitException;
            yield (new ErrorPart(
                $billingRejected
                    ? 'Crédits insuffisants ou limite d’utilisation atteinte.'
                    : 'La génération a échoué. Veuillez réessayer.'
            ))
                ->withAttribute(
                    'code',
                    $billingRejected ? 'billing_rejected' : 'generation_failed'
                )
                ->withAttribute('retryable', !$billingRejected);
            yield new FinishPart(
                'failed',
                $runId,
                $conversationId,
                $cmd->partialMessageId,
                $cmd->partialMessageId !== null
            );
        } finally {
            if (!$terminal && $hasDurableRun) {
                $this->generationRuns->cancel($runId, $cmd->partialMessageId);
            }
        }
    }

    private function assertConversationIsReadable(
        GenerateMessageCommand $cmd,
    ): void {
        $workspace = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);
        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);
        $conversation = $cmd->conversation instanceof ConversationEntity
            ? $cmd->conversation
            : $this->repo->ofId($cmd->conversation);

        $id = $cmd->conversation instanceof ConversationEntity
            ? $cmd->conversation->getId()
            : $cmd->conversation;

        if (
            !$conversation instanceof ConversationEntity
            || !($this->libraryReadPolicy ??= new LibraryItemReadPolicy())
                ->isGranted($user, $conversation, $workspace)
        ) {
            throw new LibraryItemNotFoundException($id);
        }
    }

    /**
     * @return Generator<int,StreamPartInterface|Chunk|MessageEntity,mixed,MessageEntity>
     */
    private function generate(GenerateMessageCommand $cmd, string $runId): Generator
    {
        ini_set('max_execution_time', '0');

        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        // Find the conversation
        $conversation = $cmd->conversation instanceof ConversationEntity
            ? $cmd->conversation
            : $this->repo->ofId($cmd->conversation);

        if (!($conversation instanceof ConversationEntity)) {
            throw new LibraryItemNotFoundException(
                $cmd->conversation instanceof ConversationEntity
                    ? $cmd->conversation->getId() : $cmd->conversation
            );
        }

        if ($cmd->workFolderId) {
            $this->attachWorkFolderContext($conversation, $cmd->workFolderId, $ws);
        }

        if (!$this->modelAccess->isAccessible($ws, $cmd->model, 'llm')) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        if ($this->billing !== null) {
            $this->billing->assertCanConsume($ws, $cmd->model);
        } elseif (
            !is_null($ws->getTotalCreditCount()->value)
            && (float) $ws->getTotalCreditCount()->value <= 0
        ) {
            throw new InsufficientCreditsException();
        }

        $validatedChatUploads = [];
        if ($this->uploadPolicy !== null) {
            foreach ($cmd->files as $uploadedFile) {
                $validatedChatUploads[] = $this->uploadPolicy->validate(
                    $uploadedFile,
                    UploadKind::CHAT
                );
            }
            $this->uploadPolicy->assertChatCollection($validatedChatUploads);
        }

        $parent = $cmd->parent ? $conversation->findMessage($cmd->parent) : null;
        $assistant = null;
        $cost = new CreditCount(0);
        $createdUserMessage = false;

        if ($cmd->assistant) {
            $assistant = $cmd->assistant instanceof AssistantEntity
                ? $cmd->assistant
                : $this->aRepo->ofId($cmd->assistant);
        }

        $incurredCost = new CreditCount(0);

        if ($cmd->recording) {
            $message = MessageEntity::userMessage(
                $conversation,
                new PartCollection(),
                $user,
                $cmd->model,
                new CreditCount(0),
                $parent,
                $assistant,
                $cmd->quote
            );

            yield $message;
            $createdUserMessage = true;
        } elseif ($cmd->prompt) {
            $message = MessageEntity::userMessage(
                $conversation,
                $cmd->prompt,
                $user,
                $cmd->model,
                new CreditCount(0),
                $parent,
                $assistant,
                $cmd->quote
            );

            yield $message;
            $createdUserMessage = true;
        } elseif ($cmd->parent) {
            $message = $conversation->findMessage($cmd->parent);
            if ($message->getRole() === MessageRole::ASSISTANT) {
                $message = $message->getParent();
                if (
                    $message === null
                    || $message->getRole() !== MessageRole::USER
                    || $message->getUser() === null
                ) {
                    throw new InvalidArgumentException(
                        'La réponse à régénérer ne possède pas de message utilisateur valide.'
                    );
                }
            }
            $assistant = $assistant ?: $message->getAssistant();
        } else {
            throw new \InvalidArgumentException('Prompt or parent message is required');
        }

        if ($createdUserMessage) {
            yield $this->generationPhase('accepted', $message->getId());
        }

        if ($cmd->recording) {
            $part = new ToolCallPart(uniqid('call_', true), 'dictation', []);
            yield $part->withAttribute('message_id', $message->getId());

            $resp = $this->processRecording(
                $cmd->recording,
                $ws,
                $user,
                $runId,
                $this->uploadPolicy?->validate($cmd->recording, UploadKind::AUDIO)
            );
            $message->setSpeechFile($resp['file']);
            $message->setParts($resp['content']);
            $message->setCost($resp['cost']);
            $incurredCost = new CreditCount(
                (float) $incurredCost->value + (float) $resp['cost']->value
            );

            yield $message;
        }

        foreach ($cmd->files as $fileIndex => $uploadedFile) {
            $gen = $this->getFileEntity(
                $uploadedFile,
                $conversation,
                $user,
                $runId,
                (int) $fileIndex,
                $validatedChatUploads[$fileIndex] ?? null
            );
            foreach ($gen as $chunk) {
                if ($chunk instanceof CreditCount) {
                    $incurredCost = new CreditCount(
                        (float) $incurredCost->value + (float) $chunk->value
                    );
                    continue;
                }

                yield $chunk->withAttribute('message_id', $message->getId());
            }

            $file = $gen->getReturn();
            $message->addFile($file);

            yield $message;
        }

        if ((float) $incurredCost->value > 0) {
            $message->setCost($incurredCost);
        }

        $entity = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection(),
            $message,
            new CreditCount(0),
            $cmd->model,
            $assistant
        );
        // Persist message to database immediately to handle race conditions
        // when user sends additional messages before response is complete
        $this->em->flush();
        $cmd->partialMessageId = (string) $entity->getId();

        yield $entity;
        yield $this->generationPhase('preparing', $entity->getId());

        if ($conversation->hasMeta('work_folder_id')) {
            yield $this->generationPhase('context', $entity->getId());
        }

        $service = $this->factory->create(
            MessageServiceInterface::class,
            $cmd->model
        );

        $mainReservation = $this->reserveCost(
            $ws,
            $cmd->model,
            'chat',
            $runId
        );

        $params = [];
        if ($cmd->reasoning && $cmd->reasoning !== Effort::NONE) {
            $params['reasoning'] = $cmd->reasoning instanceof Effort ? $cmd->reasoning->value : true;
        }

        $parts = new PartCollection();
        $latestCost = new CreditCount(0);
        $count = 0;
        $streamError = null;
        $legacyToolId = null;
        $legacyToolName = '';
        $legacyToolParams = [];
        $lastHeartbeatAt = microtime(true);

        try {
            yield $this->generationPhase('model', $entity->getId());

            $resp = $service->generateMessage(
                $cmd->model,
                $message,
                $params
            );

            foreach ($resp as $part) {
                if (
                    $cmd->generationRunId !== null
                    && microtime(true) - $lastHeartbeatAt >= 30.0
                ) {
                    $this->generationRuns?->heartbeat($runId);
                    $lastHeartbeatAt = microtime(true);
                }

                if ($part instanceof Chunk) {
                    $data = $part->data;

                    if ($data instanceof AbstractFileEntity) {
                        $entity->addFile($data);
                        $this->em->flush();
                        yield $entity;
                        continue;
                    }

                    if ($data instanceof AbstractLibraryItemEntity) {
                        $entity->addLibraryItem($data);
                        $streamPart = new LibraryItemPart($data);
                        $parts = ($this->assembler ??= new StreamPartAssembler())
                            ->fold($parts, $streamPart);
                        $entity->setParts($parts);
                        yield $streamPart->withAttribute('message_id', $entity->getId());
                        continue;
                    }

                    $streamPart = match (true) {
                        $data instanceof ReasoningToken => new ReasoningDeltaPart($data->value),
                        $data instanceof Token => new TextDeltaPart($data->value),
                        $data instanceof Call => new ToolCallPart(
                            $legacyToolId = uniqid('call_', true),
                            $legacyToolName = $data->name,
                            $legacyToolParams = $data->params
                        ),
                        $data instanceof CallResult => new ToolResultPart(
                            $legacyToolId ?? uniqid('call_', true),
                            $legacyToolName,
                            $legacyToolParams,
                            $data->result
                        ),
                        default => null,
                    };

                    if ($streamPart !== null) {
                        $parts = ($this->assembler ??= new StreamPartAssembler())
                            ->fold($parts, $streamPart);
                        $entity->setParts($parts);
                    }

                    yield $part->withAttribute('message_id', $entity->getId());
                    continue;
                }

                if ($part instanceof LibraryItemPart) {
                    $entity->addLibraryItem($part->item);
                    $parts = ($this->assembler ??= new StreamPartAssembler())
                        ->fold($parts, $part);
                    $entity->setParts($parts);
                    yield $part->withAttribute('message_id', $entity->getId());
                    continue;
                }

                if ($part instanceof UsagePart) {
                    $latestCost = $part->cost;
                    continue;
                }

                $parts = ($this->assembler ??= new StreamPartAssembler())->fold($parts, $part);
                $entity->setParts($parts);

                if ($part->getType() === 'tool-result') {
                    $this->em->flush();
                    $count = 0;
                } else {
                    $count++;
                    if ($count > 100) {
                        $this->em->flush();
                        $count = 0;
                    }
                }

                yield $part->withAttribute('message_id', $entity->getId());
            }

            $returnedCost = $resp->getReturn();
            if ($returnedCost instanceof CreditCount) {
                $latestCost = $returnedCost;
            }

            yield $this->generationPhase('finalizing', $entity->getId());
        } catch (Throwable $th) {
            $streamError = $th;
            $cancelled = $th instanceof GenerationCancelledException;
            $parts = ($this->assembler ??= new StreamPartAssembler())->fold(
                $parts,
                new ErrorPart(
                    $cancelled
                        ? 'La réponse a été interrompue avant sa fin.'
                        : 'La génération a échoué. Veuillez réessayer.'
                )
            );
            $entity->setParts($parts);
            $this->em->flush();
            $cmd->partialMessageId = (string) $entity->getId();
            $this->logger?->log($cancelled ? 'info' : 'error', 'Provider stream failed.', [
                'run_id' => $runId,
                'conversation_id' => (string) $conversation->getId(),
                'workspace_id' => (string) $ws->getId(),
                'model' => $cmd->model->value,
                'exception' => $th,
            ]);
        } finally {
            $assistantCost = $latestCost;

            if (
                is_null($conversation->getTitle()->value)
                && $streamError === null
                && !connection_aborted()
            ) {
                $titleModel = $ws->getSubscription()
                    ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                    : new Model('gpt-3.5-turbo');

                $titleReservation = null;
                try {
                    $titleReservation = $this->reserveCost(
                        $ws,
                        $titleModel,
                        'title',
                        $runId
                    );
                    $titleService = $this->factory->create(
                        TitleServiceInterface::class,
                        $titleModel
                    );

                    $titleLines = [];
                    $i = 0;
                    foreach ($conversation->getMessages() as $msg) {
                        $text = $msg->getText();
                        if ($text) {
                            $titleLines[] = $text;
                        }
                        $i++;
                        if ($i >= 2) {
                            break;
                        }
                    }

                    $titleResp = $titleService->generateTitle(
                        new Content(implode("\n", $titleLines)),
                        $titleModel
                    );

                    $conversation->setTitle($titleResp->title);
                    $conversation->addCost($titleResp->cost);
                    $this->settleCost(
                        $titleReservation,
                        $ws,
                        $titleResp->cost,
                        $titleModel
                    );
                    $incurredCost = new CreditCount(
                        (float) $incurredCost->value + (float) $titleResp->cost->value
                    );
                } catch (Throwable $titleError) {
                    $this->reservations?->release($titleReservation, $ws);
                    $this->logger?->warning('Conversation title generation failed.', [
                        'conversation_id' => (string) $conversation->getId(),
                        'workspace_id' => (string) $ws->getId(),
                        'model' => $titleModel->value,
                        'exception' => $titleError,
                    ]);
                }
            }

            $entity->setCost($assistantCost);
            $mainIsBillable = $this->billing?->isBillable(
                $ws,
                $cmd->model
            ) ?? true;

            if ($this->reservations !== null) {
                if ($mainIsBillable) {
                    $this->reservations->settle(
                        $mainReservation,
                        $ws,
                        $assistantCost,
                        $cmd->model
                    );
                } elseif ((float) $assistantCost->value > 0) {
                    $this->reservations->settle(
                        null,
                        $ws,
                        $assistantCost,
                        new Model('platform-services')
                    );
                }
            }

            $totalBillable = new CreditCount(
                (float) $incurredCost->value + (float) $assistantCost->value
            );

            if ($this->reservations === null && (float) $totalBillable->value > 0) {
                if ($this->billing !== null) {
                    $this->billing->consume(
                        $ws,
                        $totalBillable,
                        $mainIsBillable
                            ? $cmd->model
                            : new Model('platform-services')
                    );
                } else {
                    $ws->deductCredit($totalBillable, $this->negativeBalance);
                    $this->dispatcher->dispatch(new CreditUsageEvent($ws, $totalBillable));
                }
            }

            $this->em->flush();
        }

        if ($streamError !== null) {
            throw $streamError;
        }

        yield $entity;
        return $entity;
    }

    private function persistPartialFailure(
        GenerateMessageCommand $command,
        string $message,
    ): void {
        if ($command->partialMessageId === null) {
            return;
        }

        try {
            $conversation = $command->conversation instanceof ConversationEntity
                ? $command->conversation
                : $this->repo->ofId($command->conversation);
            if (!$conversation instanceof ConversationEntity) {
                return;
            }

            $partial = $conversation->findMessage(
                new Id($command->partialMessageId)
            );
            $parts = $partial->getParts();
            if ($parts->last() instanceof \Ai\Domain\ValueObjects\Parts\ErrorPart) {
                return;
            }

            $partial->setParts(
                ($this->assembler ??= new StreamPartAssembler())->fold(
                    $parts,
                    new ErrorPart($message)
                )
            );
            $this->em->flush();
        } catch (Throwable $failure) {
            $this->logger?->warning('Unable to mark partial chat message as interrupted.', [
                'message_id' => $command->partialMessageId,
                'exception' => $failure,
            ]);
        }
    }

    private function generationPhase(
        string $phase,
        mixed $messageId,
        ?string $label = null
    ): Chunk {
        return (new Chunk(new GenerationPhase($phase, $label)))
            ->withAttribute('message_id', $messageId);
    }

    /**
     * @return array{content: Content, cost: CreditCount, file: FileEntity}
     */
    private function processRecording(
        UploadedFileInterface $recording,
        WorkspaceEntity $workspace,
        ?UserEntity $user = null,
        string $runId = '',
        ?ValidatedUpload $upload = null,
    ): array {
        if ($upload === null) {
            $this->assertChatUploadSize($recording);
        }

        $model = new Model('whisper-1');
        $reservation = $this->reserveCost(
            $workspace,
            $model,
            'dictation',
            $runId
        );

        $name = null;
        $storedPrivately = false;
        try {
            $service = $this->factory->create(
                TranscriptionServiceInterface::class,
                $model
            );

            $ext = $upload?->extension
                ?? strtolower(pathinfo((string) $recording->getClientFilename(), PATHINFO_EXTENSION));
            if ($upload !== null) {
                $contents = $upload->contents;
            } else {
                $stream = $recording->getStream();
                $stream->rewind();
                $contents = $stream->getContents();
            }

            if ($this->privateStorage !== null) {
                $name = 'chat/audio/' . \Ramsey\Uuid\Uuid::uuid4()->toString() . '.' . $ext;
                $this->privateStorage->write($name, $contents);
                $storedPrivately = true;
                $storage = new Storage(PrivateStorageInterface::LOOKUP_KEY);
                $url = new Url();
            } else {
                $name = $this->cdn->generatePath($ext, $workspace, $user);
                $this->cdn->write('/' . $name, $contents);
                $storage = new Storage($this->cdn->getAdapterLookupKey());
                $url = new Url($this->cdn->getUrl($name));
            }

            $resp = $service->generateTranscription(
                $model,
                $this->streamFactory->createStream($contents),
                [
                    'filename' => $upload?->filename
                        ?? (string) $recording->getClientFilename(),
                    'mime_type' => $upload?->mimeType
                        ?? (string) $recording->getClientMediaType(),
                ]
            );

            $cost = $resp->cost;
            if (!$this->chargeForDictation) {
                $cost = new CreditCount(0);
            }

            $content = $resp->transcription->text;

            $file = new FileEntity(
                $storage,
                new ObjectKey($name),
                $url,
                new Size($upload?->size ?? $recording->getSize())
            );

            $this->settleCost($reservation, $workspace, $cost, $model);

            return [
                'content' => new Content($content),
                'cost' => $cost,
                'file' => $file,
            ];
        } catch (Throwable $th) {
            $this->reservations?->release($reservation, $workspace);
            if ($name !== null) {
                $storage = $storedPrivately ? $this->privateStorage : $this->cdn;
                if ($storage !== null && $storage->fileExists($name)) {
                    $storage->delete($name);
                }
            }
            throw $th;
        }
    }

    private function attachWorkFolderContext(
        ConversationEntity $conversation,
        \Shared\Domain\ValueObjects\Id $folderId,
        WorkspaceEntity $workspace
    ): void {
        try {
            $folder = $this->workFolders->ofId($folderId);
        } catch (WorkFolderNotFoundException) {
            return;
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            return;
        }

        $conversation->addMeta('work_folder_id', (string) $folder->getId());
    }

    /**
     * @return Generator<int,StreamPartInterface|CreditCount,null,FileEntity>
     * @throws RuntimeException
     * @throws UnableToWriteFile
     * @throws FilesystemException
     * @throws InvalidArgumentException
     * @throws DivisionByZeroError
     * @throws ArithmeticError
     * @throws Exception
     */
    private function getFileEntity(
        UploadedFileInterface $file,
        ConversationEntity $conversation,
        ?UserEntity $user = null,
        string $runId = '',
        int $fileIndex = 0,
        ?ValidatedUpload $upload = null,
    ): Generator {
        if ($upload === null) {
            $this->assertChatUploadSize($file);
            $stream = $file->getStream();
            $stream->rewind();
            $contents = $stream->getContents();
            $ext = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
            $size = $file->getSize();
        } else {
            $contents = $upload->contents;
            $ext = $upload->extension;
            $size = $upload->size;
        }

        $workspace = $conversation->getWorkspace();

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $gdimg = @imagecreatefromstring($contents);
            if (!$gdimg instanceof GdImage) {
                throw new InvalidArgumentException('Le fichier image est invalide ou corrompu.');
            }

            $width = imagesx($gdimg);
            $height = imagesy($gdimg);
            $blurHash = $this->generateBlurHash($gdimg, $width, $height);

            ob_start();
            $encoded = imagewebp($gdimg, null, 85);
            $webp = ob_get_clean();
            imagedestroy($gdimg);
            if (!$encoded || !is_string($webp) || $webp === '') {
                throw new InvalidArgumentException('Impossible de sécuriser l’image envoyée.');
            }

            [$name, $storage, $url] = $this->storeUserInput(
                $webp,
                'webp',
                $workspace,
                $user
            );

            return new ImageFileEntity(
                $storage,
                new ObjectKey($name),
                $url,
                new Size(strlen($webp)),
                new Width($width),
                new Height($height),
                new BlurHash($blurHash),
            );
        }

        [$name, $storage, $url] = $this->storeUserInput(
            $contents,
            $ext,
            $workspace,
            $user
        );

        try {
            yield new ToolCallPart(uniqid('call_', true), 'file_analyse', []);
            $embedable = $this->reader->read($contents, $ext);

            $file = new FileEntity(
                $storage,
                new ObjectKey($name),
                $url,
                new Size($size)
            );

            if ($embedable) {
                $model = new Model($this->embeddingModel);
                $reservation = $this->reserveCost(
                    $workspace,
                    $model,
                    'embedding:' . $fileIndex,
                    $runId
                );
                $actual = null;

                try {
                    $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
                    $resp = $service->generateEmbedding($model, $embedable);
                    $actual = $resp->cost;

                    $embedding = $resp->embedding;
                    $this->store->upsert($file->getId(), $embedding);
                    $file->markAsVectorized();

                    yield $resp->cost;
                } finally {
                    if ($actual instanceof CreditCount) {
                        $this->settleCost(
                            $reservation,
                            $workspace,
                            $actual,
                            $model
                        );
                    } else {
                        $this->reservations?->release($reservation, $workspace);
                    }
                }
            }

            return $file;
        } catch (Throwable $th) {
            $target = $storage->value === PrivateStorageInterface::LOOKUP_KEY
                ? $this->privateStorage
                : $this->cdn;
            if ($target !== null && $target->fileExists($name)) {
                $target->delete($name);
            }
            throw $th;
        }
    }

    private function assertChatUploadSize(UploadedFileInterface $file): void
    {
        $size = $file->getSize();

        if ($size !== null && $size > self::MAX_CHAT_UPLOAD_BYTES) {
            throw new InvalidArgumentException('Le fichier dépasse la limite de 25 Mo pour le Chat.');
        }
    }

    private function generateBlurHash(GdImage $image, int $width, int $height): string
    {
        if ($width > 64) {
            $height = max(1, (int) (64 / $width * $height));
            $width = 64;
            $image = imagescale($image, $width);
        }

        $pixels = [];
        for ($y = 0; $y < $height; ++$y) {
            $row = [];
            for ($x = 0; $x < $width; ++$x) {
                $index = imagecolorat($image, $x, $y);
                $colors = imagecolorsforindex($image, $index);

                $row[] = [$colors['red'], $colors['green'], $colors['blue']];
            }
            $pixels[] = $row;
        }

        $components_x = 4;
        $components_y = 3;
        return BlurhashHelper::encode($pixels, $components_x, $components_y);
    }

    /** @return array{string,Storage,Url} */
    private function storeUserInput(
        string $contents,
        string $extension,
        WorkspaceEntity $workspace,
        ?UserEntity $user,
    ): array {
        if ($this->privateStorage !== null) {
            $name = 'chat/files/' . \Ramsey\Uuid\Uuid::uuid4()->toString()
                . '.' . $extension;
            $this->privateStorage->write($name, $contents);

            return [
                $name,
                new Storage(PrivateStorageInterface::LOOKUP_KEY),
                new Url(),
            ];
        }

        $name = $this->cdn->generatePath($extension, $workspace, $user);
        $this->cdn->write('/' . $name, $contents);

        return [
            $name,
            new Storage($this->cdn->getAdapterLookupKey()),
            new Url($this->cdn->getUrl($name)),
        ];
    }

    private function reserveCost(
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $correlationId,
    ): ?string {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        return $this->reservations->reserve(
            $workspace,
            $this->costCalculator->estimate($model),
            $model,
            $operation,
            $correlationId
        );
    }

    private function settleCost(
        ?string $reservation,
        WorkspaceEntity $workspace,
        CreditCount $actual,
        Model $model,
    ): void {
        $this->reservations?->settle(
            $reservation,
            $workspace,
            $actual,
            $model
        );
    }
}
