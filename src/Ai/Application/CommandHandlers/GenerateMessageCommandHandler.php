<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use AgentWork\Infrastructure\Chat\SuggestFollowUpsTool;
use Ai\Application\Services\AnnouncedHandover;
use Ai\Application\Services\ChatCreationFiler;
use Ai\Application\Services\Context\LocalTime;
use Ai\Application\Services\PrivateModeContext;
use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\AudioTranscriptionService;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Application\Services\QuestionAnswerResolver;
use Ai\Application\Services\StreamPartAssembler;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Exceptions\KnowledgeModelNotApprovedException;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Ai\Domain\ValueObjects\Title;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Ai\Application\Services\GenerationFailureClassifier;
use Ai\Application\Services\GenerationRunService;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationFailure;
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
use Ai\Domain\ValueObjects\State;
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
use Gettext\TranslatorFunctions;
use InvalidArgumentException;
use kornrunner\Blurhash\Blurhash as BlurhashHelper;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\FilesystemException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\Picture;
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
        private Titler $titler,
        private EntityManagerInterface $em,
        private UserRepositoryInterface $userRepo,
        private WorkspaceRepositoryInterface $wsRepo,
        private LibraryItemRepositoryInterface $repo,
        private AssistantRepositoryInterface $aRepo,
        private WorkFolderRepositoryInterface $workFolders,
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
        private ?QuestionAnswerResolver $resolver = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?LibraryItemReadPolicy $libraryReadPolicy = null,
        private ?AccessDecisionService $access = null,
        private GenerationFailureClassifier $failures = new GenerationFailureClassifier(),
        private ?WorkspaceKnowledgeCitationGuard $citationGuard = null,
        private ?ApprovedKnowledgeModelPolicy $knowledgeModels = null,
        private ?ToolCollection $tools = null,
        private ?AudioTranscriptionService $dictation = null,
        private ?ChatCreationFiler $filer = null,
        private ?\Shared\Infrastructure\Performance\PerformanceRecorder $performance = null,
        private ?\Ai\Application\Services\ContentGuard $content = null,
        private ?\Ai\Application\Services\Context\ConversationCompactionService $compaction = null,
    ) {
    }

    /**
     * The person chose an Agent for this message: the work is handed to it here,
     * whatever the model would decide (27/09: Gemini Flash searched the workspace
     * instead, for 613 credits, and its handover was replaced by the citation guard).
     * The brief is the person's own request; the Agent also receives the recent
     * conversation. The chat model is not called, so this turn costs nothing.
     *
     * @return Generator<int,StreamPartInterface,mixed,CreditCount>|null null when no Agent was chosen, or it is not available here
     */
    private function chosenAgentTurn(MessageEntity $message, Model $model): ?Generator
    {
        $agentId = $message->getMeta('agent_request')['agent_id'] ?? null;
        if (!is_string($agentId) || $this->tools === null) { return null; }
        $tool = null;
        foreach ($this->tools->getToolsForMessage($message, $model) as $key => $candidate) {
            if ($key === 'call_agent' && $candidate instanceof MessageContextToolInterface) { $tool = $candidate; }
        }
        if ($tool === null || !in_array($agentId, $tool->getDefinitions()['properties']['agent_id']['enum'] ?? [], true)) { return null; }

        return self::handover($tool, $message, $model, $agentId);
    }

    private function callAgentTool(MessageEntity $message, Model $model): ?MessageContextToolInterface
    {
        foreach ($this->tools?->getToolsForMessage($message, $model) ?? [] as $key => $candidate) {
            if ($key === 'call_agent' && $candidate instanceof MessageContextToolInterface) { return $candidate; }
        }
        return null;
    }

    /** A sentence of the Chat's own, in the person's language: LocaleMiddleware registers it for a chat request. */
    private static function said(string $text): string
    {
        try {
            return TranslatorFunctions::getTranslator()->gettext($text);
        } catch (\Error) {
            return $text;
        }
    }

    /**
     * Hands the person's request to an Agent, as call_agent would. The Agent then speaks for itself, under its own
     * name: the chat only says what keeps it from starting.
     *
     * @return Generator<int,StreamPartInterface,mixed,CreditCount>
     */
    private static function handover(
        MessageContextToolInterface $tool,
        MessageEntity $message,
        Model $model,
        string $agentId,
    ): Generator {
        // A dictated message has its words in its parts only.
        $task = trim((string) $message->getText());
        $task = $task !== '' ? $task : self::said('Work on the files attached to this message.');
        $params = ['agent_id' => $agentId, 'task' => $task];
        $id = uniqid('call_', true);
        yield new ToolCallPart($id, 'call_agent', $params);
        $response = $tool->callForMessage($message, $model, null, $params);
        yield new ToolResultPart($id, 'call_agent', $params, $response->content);
        $result = json_decode($response->content, true) ?: [];
        $agent = (string) ($result['agent'] ?? '');
        $line = match ($result['status'] ?? '') {
            // Its card says it all, the reason of a refusal included.
            'started', 'passed_on', 'already_at_work', 'unavailable' => '',
            'awaiting_confirmation' => sprintf(
                self::said('I’ve prepared this for %s: check the estimate below, then start it with « Lancer ».'),
                $agent,
            ),
            default => self::said('I couldn’t hand this to the Agent right now. Please try again, or ask me directly.'),
        };
        if ($line !== '') {
            yield new TextDeltaPart($line);
        }

        return $response->cost;
    }

    /**
     * A process writes in the conversation while a message waits to leave: sent from a page that had not read those
     * lines, it opened a second branch (« 1 / 2 ») and hid them (audit 22/12). When only a process wrote after the
     * parent, the message follows what it last said. A message edited on purpose keeps its own branch.
     */
    public static function afterProcessMessages(ConversationEntity $conversation, MessageEntity $parent): MessageEntity
    {
        $last = $conversation->getLastMessage();
        for ($message = $last; $message !== null; $message = $message->getParent()) {
            if ($message->getId()->equals($parent->getId())) {
                return $last;
            }
            if (!$message->hasMeta('process_handoff') && !$message->hasMeta('process_user_action')) {
                break;
            }
        }

        return $parent;
    }

    /**
     * t26 (02/10): the chat said an Agent was taking the work but never called it, and the person waited for
     * nothing. A sentence does not start a work, and cannot be left untrue either: the answer then says that nothing
     * has started, with the button that hands the work over. The person decides.
     *
     * @param Generator<int,mixed,mixed,mixed> $answer
     * @return Generator<int,mixed,mixed,mixed>
     */
    private function offerAnnouncedHandover(Generator $answer, MessageEntity $message, Model $model): Generator
    {
        $text = '';
        $skip = false;
        $pendingCallIds = [];
        foreach ($answer as $part) {
            $data = $part instanceof Chunk ? $part->data : $part;
            if ($data instanceof TextDeltaPart) { $text .= $data->delta; }
            elseif ($data instanceof Token && !$data instanceof ReasoningToken) { $text .= $data->value; }
            if ($data instanceof ToolCallPart || $data instanceof Call) {
                if (in_array($data->name, ['call_agent', 'workflow', 'ask_questions', 'pick_voice'], true)) {
                    $skip = true;
                }
                if ($data instanceof ToolCallPart) {
                    $pendingCallIds[$data->id] = true;
                }
            } elseif ($data instanceof ToolResultPart) {
                unset($pendingCallIds[$data->id]);
            }
            yield $part;
        }
        $cost = $answer->getReturn();
        // Nothing to offer when the turn already delegated, touched a workflow, or paused on an interactive tool.
        if ($skip || $pendingCallIds !== []) {
            return $cost;
        }
        $tool = $this->callAgentTool($message, $model);
        $agents = $tool !== null && method_exists($tool, 'agents') ? $tool->agents() : [];
        $agentId = AnnouncedHandover::agentFor($text, $agents);
        if ($agentId !== null) {
            $context = ['agent_id' => $agentId, 'model' => $model->value];
            $this->logger?->warning('The chat announced an Agent without calling it: a button offers it.', $context);
            $label = sprintf(self::said('Yes, hand it to %s'), array_column($agents, 'name', 'id')[$agentId]);
            $item = ['label' => $label, 'kind' => 'prompt', 'prompt' => $label, 'agent_id' => $agentId];
            $params = ['items' => [$item + ['primary' => true]]];
            $offerId = uniqid('call_', true);
            yield new TextDeltaPart("\n\n" . self::said('Nothing has started yet: confirm below and it begins.'));
            yield new ToolCallPart($offerId, SuggestFollowUpsTool::KEY, $params);
            $offer = SuggestFollowUpsTool::buildPayload([['id' => $offerId] + $params['items'][0]]);
            yield new ToolResultPart($offerId, SuggestFollowUpsTool::KEY, $params, $offer);
        }
        return $cost;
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
                yield new ErrorPart(
                    $status === 'cancelled'
                        ? 'The previous generation was cancelled.'
                        : 'The previous generation failed.',
                    $status === 'cancelled'
                        ? 'generation_cancelled'
                        : GenerationFailureClassifier::FALLBACK_CODE,
                    true,
                    $runId,
                );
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
                new GenerationFailure(
                    'generation_cancelled',
                    'The response was interrupted before it finished.',
                    true,
                    $runId,
                )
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

            // The run id is both what the log line is keyed by and what the
            // chat now shows, so a reported failure maps to its trace without
            // asking the reader to reproduce it.
            $failure = $this->failures->classify($th, $runId);

            $this->persistPartialFailure($cmd, $failure);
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
                'failure_code' => $failure->code,
                'exception' => $th,
            ]);

            yield new ErrorPart(
                $failure->message,
                $failure->code,
                $failure->retryable,
                $failure->reference,
            );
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
        $workspace = $this->resolveWorkspace($cmd);
        $user = $this->resolveUser($cmd);
        $conversation = $this->resolveConversation($cmd);
        $conversationId = $this->conversationIdentifier($cmd);

        if (!$conversation instanceof ConversationEntity) {
            throw new LibraryItemNotFoundException($conversationId);
        }

        if (!$this->belongsToActiveWorkspace($conversation, $workspace, $user)) {
            throw new LibraryItemNotFoundException($conversationId);
        }

        $accessMode = AccessPolicyMode::current();
        $canEdit = $this->canEditConversation(
            $conversation,
            $workspace,
            $user,
            $accessMode,
        );
        if (!$canEdit) {
            throw new LibraryItemNotFoundException($conversationId);
        }
    }

    /**
     * The person's own first words, cut on a word: the title of a conversation the titling model may not read
     * sends nothing to any model (15/11, every conversation that made an Agent was titled « Workspace knowledge »).
     */
    public static function ownTitle(ConversationEntity $conversation): ?string
    {
        foreach ($conversation->getMessages() as $message) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $message->getText()));
            if ($message->getRole()->value !== 'user' || $text === '') {
                continue;
            }
            if (mb_strlen($text) <= 60) {
                return $text;
            }
            $cut = mb_substr($text, 0, 60);
            $space = mb_strrpos($cut, ' ');

            return rtrim($space > 20 ? mb_substr($cut, 0, $space) : $cut, ' ,;:.') . '…';
        }

        return null;
    }

    private function conversationUsesKnowledge(ConversationEntity $conversation): bool
    {
        if (
            $conversation->getMeta('ax_brain_knowledge_used') === true
            || $conversation->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META) === true
        ) {
            return true;
        }
        foreach ($conversation->getMessages() as $message) {
            foreach ($message->getParts()->all() as $part) {
                if ($part instanceof ToolPart && $part->name === WorkspaceKnowledgeCitationGuard::TOOL) {
                    return true;
                }
            }
        }
        return false;
    }

    private function setStreamSnapshot(MessageEntity $entity, PartCollection $parts, bool $knowledgePending): void
    {
        if ($knowledgePending) {
            $entity->setContent(new Content(''));
            $entity->setParts(($this->citationGuard ??= new WorkspaceKnowledgeCitationGuard())->pendingSnapshot($parts));
            return;
        }
        $entity->setParts($parts);
    }

    private function resolveWorkspace(
        GenerateMessageCommand $command,
    ): WorkspaceEntity {
        return $command->workspace instanceof WorkspaceEntity
            ? $command->workspace
            : $this->wsRepo->ofId($command->workspace);
    }

    private function resolveUser(GenerateMessageCommand $command): UserEntity
    {
        return $command->user instanceof UserEntity
            ? $command->user
            : $this->userRepo->ofId($command->user);
    }

    private function resolveConversation(
        GenerateMessageCommand $command,
    ): AbstractLibraryItemEntity {
        return $command->conversation instanceof ConversationEntity
            ? $command->conversation
            : $this->repo->ofId($command->conversation);
    }

    private function conversationIdentifier(GenerateMessageCommand $command): Id
    {
        return $command->conversation instanceof ConversationEntity
            ? $command->conversation->getId()
            : $command->conversation;
    }

    private function belongsToActiveWorkspace(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): bool {
        return $workspace->hasUser($user)
            && $conversation->getWorkspace()->getId()->equals(
                $workspace->getId()
            );
    }

    private function canEditConversation(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        AccessPolicyMode $accessMode,
    ): bool {
        if ($accessMode === AccessPolicyMode::ENFORCE) {
            return $this->access !== null
                && $this->access->isGranted(
                    AccessCapability::EDIT,
                    $user,
                    $conversation,
                );
        }

        return ($this->libraryReadPolicy ??= new LibraryItemReadPolicy())
            ->isGranted($user, $conversation, $workspace);
    }

    /**
     * @return Generator<int,StreamPartInterface|Chunk|MessageEntity,mixed,MessageEntity>
     */
    private function generate(GenerateMessageCommand $cmd, string $runId): Generator
    {
        // Where a chat turn spends its time (recette 26/09: 19-91 s before an
        // Agent handoff): recorded once per turn as a chat.turn event.
        $turnStart = microtime(true);
        $turn = ['first_part_ms' => null, 'first_text_ms' => null, 'model_ms' => null, 'tools' => ''];
        $turnMark = static fn () => (int) round((microtime(true) - $turnStart) * 1000);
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

        if ($this->conversationUsesKnowledge($conversation)
            && !($this->knowledgeModels ??= new ApprovedKnowledgeModelPolicy())->allows($cmd->model)) {
            throw new KnowledgeModelNotApprovedException();
        }

        // Continuing a saved chat while private mode is on: what its tools
        // make (images, videos, speech) belongs to the chat and has to outlive
        // the session, or the chat would end up with broken media in it.
        if (!$conversation->isTemporary()) {
            $this->privateMode->suspend();
        }

        if ($cmd->workFolderId) {
            $this->attachWorkFolderContext($conversation, $cmd->workFolderId, $ws, $user);
        }

        if (!$this->modelAccess->isAccessible($ws, $cmd->model, 'llm')) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        // g02: the platform's content rules, before any provider sees the message.
        $this->content?->assertAllowed($cmd->prompt?->value, 'chat', (string) $ws->getId(), (string) $user->getId(), $cmd->model->value);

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
        $written = $cmd->prompt || $cmd->files || $cmd->recording || ($cmd->comments && !$cmd->comments->isEmpty());
        if ($parent !== null && $cmd->answers === null && $written) {
            $parent = self::afterProcessMessages($conversation, $parent);
        }
        $assistant = null;
        $cost = new CreditCount(0);
        $createdUserMessage = false;

        if ($parent && $cmd->answers === null) {
            // A new turn after one parked on a tool that no longer exists:
            // release that call first, or the history sent to the model
            // would hold a call with no result, which every provider
            // refuses. Answering goes through the resolver, which does the
            // same.
            $this->resolver?->repairOrphans($parent);
        }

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
                $cmd->quote,
                $cmd->comments
            );
            $this->tagAgentRequest($message, $cmd);

            yield $message;
            $createdUserMessage = true;
        } elseif (
            $cmd->prompt
            || $cmd->files
            || ($cmd->comments && !$cmd->comments->isEmpty())
        ) {
            // A message does not have to carry text. An attachment, or a round
            // of Canvas comments, is the message. The composer always sends a
            // parent_id, so this has to be decided before the regenerate branch
            // below â€” otherwise a promptless message would silently regenerate
            // the previous answer instead of sending.
            $message = MessageEntity::userMessage(
                $conversation,
                $cmd->prompt ?? new Content(),
                $user,
                $cmd->model,
                new CreditCount(0),
                $parent,
                $assistant,
                $cmd->quote,
                $cmd->comments
            );
            $this->tagAgentRequest($message, $cmd);

            yield $message;
            $createdUserMessage = true;
        } elseif ($cmd->answers !== null && $cmd->parent) {
            // Resuming a turn the model parked on a clarifying-questions call.
            // Must be tested before the regenerate branch below, or answering
            // would be mistaken for a plain regenerate. The answers are written
            // into the pending tool part, so the history builders replay them
            // as that call's result.
            $resolver = $this->resolver
                ?? throw new RuntimeException('Clarifying answers cannot be resolved here.');
            $message = $resolver->resolve(
                $conversation,
                $cmd->parent,
                $cmd->answers,
                $this->em->flush(...),
            );

            $this->em->flush();

            // Push the message that asked back to the client. It already has
            // it, but with the call still pending â€” without this the answers
            // only appear on the next page load, because everything else in
            // this stream describes the *new* message being generated.
            yield $message;

            $assistant = $assistant ?: $message->getAssistant();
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
                        'The response to regenerate has no valid user message.'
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
                $cmd->agentId !== null,
                $user,
                $runId,
                (int) $fileIndex,
                $validatedChatUploads[$fileIndex] ?? null,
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

        // The answer is held back for the citation check only once the
        // documents tool is actually called (switched on in the loop below):
        // before that, nothing it says comes from a document. Holding every
        // message of an equipped workspace cost it streaming, its reasoning
        // and five tool rounds, for no protection.
        $knowledgeAnswerBuffering = false;
        $mainReservation = $this->reserveCost(
            $ws,
            $cmd->model,
            'chat',
            $runId,
            $message,
            0,
        );

        $params = [];
        if ($cmd->reasoning && $cmd->reasoning !== Effort::NONE) {
            $params['reasoning'] = $cmd->reasoning instanceof Effort ? $cmd->reasoning->value : true;
        }

        $parts = new PartCollection();
        $latestCost = new CreditCount(0);
        // Characters of answer and reasoning already sent to the reader. Most
        // providers report usage only at the very end, so a run that dies
        // mid-stream would otherwise settle at zero while the tokens were
        // spent; this keeps a floor to bill in that case.
        $streamedChars = 0;
        $count = 0;
        $streamError = null;
        $legacyToolId = null;
        $legacyToolName = '';
        $legacyToolParams = [];
        $lastHeartbeatAt = microtime(true);
        $bufferedKnowledgeText = '';
        $suspended = false;

        // Carry the generation state on the conversation itself, so an
        // abandoned or failed stream is still visible after a reload. A stream
        // the user walks away from is left PROCESSING and swept to FAILED by
        // the EndFailedGenerations cron listener.
        // Saved at once: a page opened again meanwhile must know that the answer is being written (25/12).
        $conversation->setState(State::PROCESSING);
        $this->em->flush();

        try {
            if (
                $this->compaction !== null
                && $this->compaction->needsAutoCompaction($conversation, $message, $cmd->model)
            ) {
                yield $this->generationPhase('compacting', $entity->getId());
                $this->compaction->compactIfNeeded($conversation, $message, $cmd->model, $runId);
            }

            yield $this->generationPhase('model', $entity->getId());
            $turn['model_ms'] = $turnMark();

            $resp = $this->chosenAgentTurn($message, $cmd->model) ?? $this->offerAnnouncedHandover(
                $service->generateMessage($cmd->model, $message, $params),
                $message,
                $cmd->model,
            );

            foreach ($resp as $part) {
                $turn['first_part_ms'] ??= $turnMark();
                $timed = $part instanceof Chunk ? $part->data : $part;
                if (($timed instanceof Token || $timed instanceof TextDeltaPart) && $turn['first_text_ms'] === null) { $turn['first_text_ms'] = $turnMark(); }
                if ($timed instanceof Call || $timed instanceof ToolCallPart) { $turn['tools'] .= ($turn['tools'] === '' ? '' : ';') . $timed->name . ':' . $turnMark(); }
                if ($timed instanceof CallResult || $timed instanceof ToolResultPart) { $turn['tools'] .= '-' . $turnMark(); }
                if (
                    $cmd->generationRunId !== null
                    && microtime(true) - $lastHeartbeatAt >= 3.0
                ) {
                    if ($this->generationRuns?->heartbeat($runId) === false) {
                        throw new GenerationCancelledException();
                    }
                    // What is written so far: a page opened again reads it, and a stop keeps it.
                    $this->em->flush();
                    $lastHeartbeatAt = microtime(true);
                }

                if ($part instanceof Chunk) {
                    $data = $part->data;

                    if ($data instanceof AbstractFileEntity) {
                        $entity->addFile($data);
                        $this->fileInWorkFolder($conversation, $data, $ws, $user, $cmd->model);
                        $this->em->flush();
                        yield $entity;
                        continue;
                    }

                    if ($data instanceof AbstractLibraryItemEntity) {
                        $entity->addLibraryItem($data);
                        $this->itemInWorkFolder($conversation, $data, $user);
                        $streamPart = new LibraryItemPart($data);
                        $parts = ($this->assembler ??= new StreamPartAssembler())
                            ->fold($parts, $streamPart);
                        $this->setStreamSnapshot($entity, $parts, $knowledgeAnswerBuffering);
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


                        if ($streamPart instanceof TextDeltaPart || $streamPart instanceof ReasoningDeltaPart) {
                            $streamedChars += strlen($streamPart->delta);
                        }

                        if (
                            ($streamPart instanceof ToolCallPart || $streamPart instanceof ToolResultPart)
                            && $streamPart->name === WorkspaceKnowledgeCitationGuard::TOOL
                        ) {
                            $knowledgeAnswerBuffering = true;
                            $conversation->addMeta('ax_brain_knowledge_used', true);
                        }
                        $this->setStreamSnapshot($entity, $parts, $knowledgeAnswerBuffering);

                        if ($knowledgeAnswerBuffering && $streamPart instanceof TextDeltaPart) {
                            $bufferedKnowledgeText .= $streamPart->delta;
                            continue;
                        }

                        if ($knowledgeAnswerBuffering && in_array($streamPart->getType(), ['reasoning-delta', 'reasoning-section-start', 'source'], true)) {
                            continue;
                        }
                        if (
                            $streamPart instanceof ToolResultPart
                            && $streamPart->name === WorkspaceKnowledgeCitationGuard::TOOL
                        ) {
                            // The raw tool JSON contains the passages used by
                            // the model. It must never cross the browser stream.
                            continue;
                        }
                    }

                    yield $part->withAttribute('message_id', $entity->getId());
                    continue;
                }

                if ($part instanceof LibraryItemPart) {
                    $entity->addLibraryItem($part->item);
                    $this->itemInWorkFolder($conversation, $part->item, $user);
                    $parts = ($this->assembler ??= new StreamPartAssembler())
                        ->fold($parts, $part);
                    $this->setStreamSnapshot($entity, $parts, $knowledgeAnswerBuffering);
                    yield $part->withAttribute('message_id', $entity->getId());
                    continue;
                }

                if ($part instanceof UsagePart) {
                    $latestCost = $part->cost;
                    continue;
                }

                if ($part instanceof TextDeltaPart || $part instanceof ReasoningDeltaPart) {
                    $streamedChars += strlen($part->delta);
                }

                $parts = ($this->assembler ??= new StreamPartAssembler())->fold($parts, $part);

                if (
                    ($part instanceof ToolCallPart || $part instanceof ToolResultPart)
                    && $part->name === WorkspaceKnowledgeCitationGuard::TOOL
                ) {
                    $knowledgeAnswerBuffering = true;
                    $conversation->addMeta('ax_brain_knowledge_used', true);
                }
                $this->setStreamSnapshot($entity, $parts, $knowledgeAnswerBuffering);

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

                if ($knowledgeAnswerBuffering && $part instanceof TextDeltaPart) {
                    $bufferedKnowledgeText .= $part->delta;
                    continue;
                }

                if ($knowledgeAnswerBuffering && in_array($part->getType(), ['reasoning-delta', 'reasoning-section-start', 'source'], true)) {
                    continue;
                }
                if (
                    $part instanceof ToolResultPart
                    && $part->name === WorkspaceKnowledgeCitationGuard::TOOL
                ) {
                    continue;
                }

                yield $part->withAttribute('message_id', $entity->getId());
            }

            $this->performance?->record('chat.turn', (float) $turnMark(), ['model' => (string) $cmd->model->value] + $turn);

            $returnedCost = $resp->getReturn();
            if ($returnedCost instanceof CreditCount) {
                $latestCost = $returnedCost;
            }

            $guarded = ($this->citationGuard ??= new WorkspaceKnowledgeCitationGuard())
                ->finalize($parts);
            if ($knowledgeAnswerBuffering || $guarded->knowledgeUsed) {
                $parts = new PartCollection(array_values(array_filter($guarded->parts->all(),
                    static fn (mixed $part): bool => !$part instanceof ReasoningPart)));
                $entity->setContent(new Content(''));
                $entity->setParts($parts);

                $clientText = $guarded->replacedWithSafeAbstention
                    ? (string) $guarded->parts->toPlainText()
                    : $bufferedKnowledgeText;
                if ($clientText !== '') {
                    yield (new TextDeltaPart($clientText))
                        ->withAttribute('message_id', $entity->getId());
                }

                if ($guarded->replacedWithSafeAbstention) {
                    $this->logger?->warning('AX Brain answer failed citation validation.', [
                        'run_id' => $runId,
                        'conversation_id' => (string) $conversation->getId(),
                        'workspace_id' => (string) $ws->getId(),
                        'reason' => $guarded->reason,
                    ]);
                }
            }

            // The provider ended the turn on a tool only the user can answer.
            // The generation is not finished, it is parked — see
            // InteractiveToolInterface.
            $suspended = $this->resolver !== null
                && $this->resolver->findPending($parts) !== [];

            yield $this->generationPhase('finalizing', $entity->getId());
        } catch (Throwable $th) {
            $streamError = $th;
            if ($knowledgeAnswerBuffering) {
                $parts = ($this->citationGuard ??= new WorkspaceKnowledgeCitationGuard())->interrupted($parts)->parts;
                $parts = new PartCollection(array_values(array_filter($parts->all(),
                    static fn (mixed $part): bool => !$part instanceof ReasoningPart)));
            }
            $cancelled = $th instanceof GenerationCancelledException;
            // Classified here, not later: persistPartialFailure() leaves an
            // existing ErrorPart alone, so a generic text written now is what
            // the conversation shows forever after a reload.
            $failure = $cancelled ? null : $this->failures->classify($th, $runId);
            $parts = ($this->assembler ??= new StreamPartAssembler())->fold(
                $parts,
                $failure === null
                    ? new ErrorPart(
                        'The response was interrupted before it finished.',
                        'generation_cancelled',
                        true,
                        $runId,
                    )
                    : new ErrorPart(
                        $failure->message,
                        $failure->code,
                        $failure->retryable,
                        $failure->reference,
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
            if ($streamError !== null) {
                $conversation->setState(State::FAILED);
            } elseif ($suspended) {
                // Neither running nor done: waiting on the user. The stale
                // generation sweep only looks at DRAFT/QUEUED/PROCESSING, so
                // this survives until it is answered.
                $conversation->setState(State::AWAITING_INPUT);
            } else {
                $conversation->markCompleted();
            }

            $assistantCost = $latestCost;

            if (
                is_null($conversation->getTitle()->value)
                && $streamError === null
            ) {
                $titleModel = $this->titler->getModel();

                if ($this->conversationUsesKnowledge($conversation)
                    && !($this->knowledgeModels ??= new ApprovedKnowledgeModelPolicy())->allows($titleModel)) {
                    $conversation->setTitle(new Title(self::ownTitle($conversation)
                        ?? (function_exists('__') ? __('Workspace knowledge') : 'Workspace knowledge')));
                } else {
                    $titleReservation = null;
                    try {
                        $titleReservation = $this->reserveCost(
                            $ws,
                            $titleModel,
                            'title',
                            $runId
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

                        $titleResp = $this->titler->generate(
                            new Content(implode("\n", $titleLines)),
                            $user->getLanguage()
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
            }

            $mainIsBillable = $this->billing?->isBillable(
                $ws,
                $cmd->model
            ) ?? true;

            // Failed mid-stream before the provider's usage arrived: bill at
            // least the text the reader already received. BYOK keys never pay
            // platform credit for tokens, so the floor only applies when the
            // run is billable here.
            if ($streamError !== null && $mainIsBillable && $this->costCalculator !== null) {
                $floor = $this->costCalculator->estimateStreamedOutput($cmd->model, $streamedChars);
                if ((float) $floor->value > (float) $assistantCost->value) {
                    $assistantCost = $floor;
                }
            }

            $entity->setCost($assistantCost);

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
        GenerationFailure $failure,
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
                    new ErrorPart(
                        $failure->message,
                        $failure->code,
                        $failure->retryable,
                        $failure->reference,
                    )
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
     * La dictée vit dans son propre service depuis que le mode agent s'en
     * sert aussi : une seule écriture, une seule réservation de crédits.
     *
     * @return array{content: Content, cost: CreditCount, file: FileEntity}
     */
    private function processRecording(
        UploadedFileInterface $recording,
        WorkspaceEntity $workspace,
        ?UserEntity $user = null,
        string $runId = '',
        ?ValidatedUpload $upload = null,
    ): array {
        return $this->dictation->dictate(
            $recording,
            $workspace,
            $user,
            $runId,
            $upload
        );
    }

    /**
     * Ce que la personne a choisi dans le composeur pour l'Agent : le mode
     * d'exécution, et l'Agent qu'elle a activé elle-même. L'outil qui mobilise
     * l'Agent le relit sur ce message ; le serveur le valide au lancement.
     */
    private function tagAgentRequest(MessageEntity $message, GenerateMessageCommand $cmd): void
    {
        // Les réglages du Studio vont avec le message : l'outil du chat ou l'Agent les relit.
        if ($cmd->studio !== null) {
            $message->addMeta('studio_brief', $cmd->studio);
        }

        if ($cmd->processId !== null) {
            $message->addMeta('process_launch', $cmd->processId);
        }

        if ($cmd->librarySources !== []) {
            $message->addMeta('library_sources', $cmd->librarySources);
        }

        // « Style du projet » on (lot 8 of « Projets »): the Chat and the Agent read it on this message.
        if ($cmd->projectStyle) {
            $message->addMeta('project_style', true);
        }

        if ($cmd->timezone !== null) {
            $message->addMeta(LocalTime::META, $cmd->timezone);
        }

        if ($cmd->authorizationMode === null && $cmd->agentId === null) {
            return;
        }

        $message->addMeta('agent_request', array_filter([
            'authorization_mode' => $cmd->authorizationMode,
            'agent_id' => $cmd->agentId,
        ], static fn ($value) => $value !== null));
    }

    /**
     * Whether giving the conversation this folder moves it, which waits for a preview and a confirmation. A new
     * conversation, still empty and in no folder, is not moved: the folder joined with its first message is where
     * it starts (14/11: the chat failed on its first message with a folder attached).
     */
    public static function movesFolder(ConversationEntity $conversation, \WorkFolder\Domain\Entities\WorkFolderEntity $folder): bool
    {
        $current = $conversation->getWorkFolder();
        if ($current === null && $conversation->getLastMessage() === null) {
            return false;
        }

        return $current?->getId()->equals($folder->getId()) !== true;
    }

    private function attachWorkFolderContext(
        ConversationEntity $conversation,
        \Shared\Domain\ValueObjects\Id $folderId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        try {
            $folder = $this->workFolders->ofId($folderId);
        } catch (WorkFolderNotFoundException) {
            return;
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            return;
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            if (
                $this->access === null
                || !$this->access->isGranted(AccessCapability::READ, $user, $folder)
            ) {
                return;
            }
            if (self::movesFolder($conversation, $folder)) {
                throw new RuntimeException(
                    'Preview and confirm the conversation move before changing its work folder.',
                );
            }
        }

        $conversation->setWorkFolder($folder);
    }

    /**
     * Un fichier produit par le chat (Word, Excel, PDF…) devient un document
     * de la Bibliothèque, comme un livrable de l'Agent (MissionArtifacts),
     * pour être rangé dans le dossier de la conversation.
     */
    private function fileInWorkFolder(
        ConversationEntity $conversation,
        AbstractFileEntity $file,
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
    ): void {
        if ($conversation->getWorkFolder() === null || !$file instanceof FileEntity) {
            return;
        }

        $name = (string) ($file->getMeta('name') ?: basename($file->getObjectKey()->value));
        $document = new DocumentEntity($workspace, $user, $model, new Title(mb_substr($name, 0, 100)));
        $document->attachFile($file);
        $this->em->persist($file);
        $this->em->persist($document);
        $this->itemInWorkFolder($conversation, $document, $user);
    }

    private function itemInWorkFolder(
        ConversationEntity $conversation,
        AbstractLibraryItemEntity $item,
        UserEntity $user,
    ): void {
        ($this->filer ??= new ChatCreationFiler($this->em))->file($conversation, $item, $user);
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
        bool $isForAgent,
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
        // Le nom choisi par la personne : le stockage ne garde qu'une clé, et la
        // pièce jointe s'affichait « Fichier » dans la conversation.
        $clientName = mb_substr(basename(str_replace('\\', '/', $upload?->filename ?? (string) $file->getClientFilename())), 0, 200);

        $workspace = $conversation->getWorkspace();

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $gdimg = Picture::open($contents)
                ?? throw new InvalidArgumentException('The image file is invalid or corrupted.');

            $width = imagesx($gdimg);
            $height = imagesy($gdimg);
            $blurHash = $this->generateBlurHash($gdimg, $width, $height);

            ob_start();
            $encoded = imagewebp($gdimg, null, 85);
            $webp = ob_get_clean();
            imagedestroy($gdimg);
            if (!$encoded || !is_string($webp) || $webp === '') {
                throw new InvalidArgumentException('Couldn’t secure the uploaded image.');
            }

            [$name, $storage, $url] = $this->storeUserInput(
                $webp,
                'webp',
                $workspace,
                $user
            );

            $image = new ImageFileEntity(
                $storage,
                new ObjectKey($name),
                $url,
                new Size(strlen($webp)),
                new Width($width),
                new Height($height),
                new BlurHash($blurHash),
            );
            if ($clientName !== '') { $image->addMeta('name', $clientName); }

            return $image;
        }

        [$name, $storage, $url] = $this->storeUserInput(
            $contents,
            $ext,
            $workspace,
            $user
        );

        try {
            yield new ToolCallPart(uniqid('call_', true), 'file_analyse', []);
            $file = new FileEntity(
                $storage,
                new ObjectKey($name),
                $url,
                new Size($size)
            );
            if ($clientName !== '') { $file->addMeta('name', $clientName); }

            try {
                yield from $this->index($file, $contents, $ext, $workspace, 'embedding:' . $fileIndex, $runId);
            } catch (Throwable $unread) {
                // An Agent opens the file itself: it does not wait for the chat's own way of reading it.
                if (!$isForAgent) {
                    throw $unread;
                }
                $this->logger?->warning('A file given to an Agent could not be indexed for the chat.', [
                    'extension' => $ext,
                    'exception' => $unread,
                ]);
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

    /**
     * Makes the text of a file searchable in its conversation; one without text is left as it is.
     *
     * @return Generator<int,CreditCount>
     */
    private function index(
        FileEntity $file,
        string $contents,
        string $ext,
        WorkspaceEntity $workspace,
        string $operation,
        string $runId,
    ): Generator {
        $embedable = $this->reader->read($contents, $ext);
        if (!$embedable) {
            return;
        }

        $model = new Model($this->embeddingModel);
        $reservation = $this->reserveCost($workspace, $model, $operation, $runId);
        try {
            $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
            $resp = $service->generateEmbedding($model, $embedable);
        } catch (Throwable $unavailable) {
            $this->reservations?->release($reservation, $workspace);
            // The message does not fail for it: the file is still read page by page (essai 25/12).
            $this->logger?->warning('A joined file could not be indexed.', [
                'extension' => $ext,
                'exception' => $unavailable,
            ]);

            return;
        }
        $this->settleCost($reservation, $workspace, $resp->cost, $model);
        $this->store->upsert($file->getId(), $resp->embedding);
        $file->markAsVectorized();

        yield $resp->cost;
    }

    private function assertChatUploadSize(UploadedFileInterface $file): void
    {
        $size = $file->getSize();

        if ($size !== null && $size > self::MAX_CHAT_UPLOAD_BYTES) {
            throw new InvalidArgumentException('The file exceeds the 25 MB limit for the chat.');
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
        ?MessageEntity $inputMessage = null,
        int $toolRounds = 0,
    ): ?string {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        $inputCharacters = 0;
        $snapshots = $inputMessage !== null
            ? $inputMessage->getConversation()->getCompactionSnapshots()
            : [];
        $cursor = $inputMessage;
        for ($depth = 0; $cursor !== null && $depth < 100; ++$depth) {
            $cursorId = (string) $cursor->getId()->getValue();
            if ($depth > 0 && isset($snapshots[$cursorId])) {
                $inputCharacters += mb_strlen($snapshots[$cursorId]->summaryText);
                break;
            }
            $inputCharacters += mb_strlen($cursor->getContent()->value ?? '');
            $cursor = $cursor->getParent();
        }
        return $this->reservations->reserve(
            $workspace,
            $inputMessage === null ? $this->costCalculator->estimate($model)
                : $this->costCalculator->estimateChat($model, $inputCharacters, $toolRounds),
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
