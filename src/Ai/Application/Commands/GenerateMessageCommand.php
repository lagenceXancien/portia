<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Effort;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Comments;
use Ai\Domain\ValueObjects\Quote;
use Assistant\Domain\Entities\AssistantEntity;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(GenerateMessageCommandHandler::class)]
class GenerateMessageCommand
{
    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;
    public Id|ConversationEntity $conversation;
    public Model $model;
    public ?Content $prompt = null;
    public ?Quote $quote = null;
    public ?Comments $comments = null;
    public null|bool|Effort $reasoning = null;
    public null|Id|AssistantEntity $assistant = null;
    public null|Id|MessageEntity $parent = null;
    public ?Id $workFolderId = null;

    /** Le mode d'exécution choisi pour un Agent, validé au lancement. */
    public ?string $authorizationMode = null;

    /** The person's time zone, as their browser gives it. */
    public ?string $timezone = null;

    /** L'Agent que la personne a activé elle-même dans le composeur. */
    public ?string $agentId = null;

    /** The process whose « Launch » the person pressed: its name alone may belong to several. */
    public ?string $processId = null;

    /** Les réglages du Studio choisis dans le chat (mode Image ou Vidéo), déjà nettoyés. */
    public ?array $studio = null;

    /**
     * Des vidéos et des sons de la Bibliothèque joints au message, par identifiant (accès
     * vérifié) : un Agent les reçoit comme sources ; le modèle du chat ne les lit pas.
     *
     * @var list<string>
     */
    public array $librarySources = [];

    /** « Style du projet » turned on in the composer (lot 8 of « Projets »). */
    public bool $projectStyle = false;

    /**
     * Answers to a clarifying-questions call left pending on the parent
     * message. Present only when resuming a suspended turn.
     *
     * @var array<string,mixed>|null
     */
    public ?array $answers = null;

    /** @var UploadedFileInterface[] */
    public array $files = [];
    public ?UploadedFileInterface $recording = null; // Recording file
    public ?string $idempotencyKey = null;
    public ?string $generationRunId = null;
    public ?string $generationRunStatus = null;
    public ?string $completedMessageId = null;
    public ?string $partialMessageId = null;

    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
        string|Id|ConversationEntity $conversation,
        string|Model $model,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
        $this->conversation = is_string($conversation) ? new Id($conversation) : $conversation;
        $this->model = is_string($model) ? new Model($model) : $model;
    }

    public function setPrompt(string|Content $prompt): void
    {
        $this->prompt = is_string($prompt) ? new Content($prompt) : $prompt;
    }

    public function setAssistant(string|Id|AssistantEntity $assistant): self
    {
        $this->assistant = is_string($assistant) ? new Id($assistant) : $assistant;
        return $this;
    }

    public function setQuote(string $quote): void
    {
        $this->quote = new Quote($quote);
    }

    /**
     * Canvas comments are kept structured for rendering, and additionally fed
     * to the model through the existing quote channel â€” every provider already
     * places a message's quote into the history it builds, so the annotated
     * passages reach the model without six provider-specific changes.
     */
    public function setComments(array $comments): void
    {
        $this->comments = new Comments($comments);

        if (!$this->comments->isEmpty() && !$this->quote) {
            $this->quote = new Quote($this->comments->toPrompt());
        }
    }

    public function setReasoning(bool|string|Effort $reasoning): void
    {
        $this->reasoning = is_string($reasoning) ? Effort::from($reasoning) : $reasoning;
    }

    public function setGenerationRun(
        string $runId,
        string $idempotencyKey,
        string $status,
        ?string $completedMessageId = null,
    ): void {
        $this->generationRunId = $runId;
        $this->generationRunStatus = $status;
        $this->idempotencyKey = $idempotencyKey;
        $this->completedMessageId = $completedMessageId;
    }

    public function setParent(string $parent): void
    {
        $this->parent = new Id($parent);
    }

    public function setWorkFolder(string|Id $folder): void
    {
        $this->workFolderId = is_string($folder) ? new Id($folder) : $folder;
    }

    /**
     * @param array<string,mixed> $answers
     */
    public function setAnswers(array $answers): void
    {
        $this->answers = $answers;
    }
}
