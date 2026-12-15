<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart, ToolPart};
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * A workflow launched without a conversation (lot 11.4 of « Projets »: by a Routine, by an event of a project, by the
 * workflow before it) is followed in the Chat all the same: it opens its own conversation in its project, in the name
 * of whoever it runs for, with its card; one that follows another posts its card in that one's conversation.
 */
class WorkflowThread
{
    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private EntityManagerInterface $em,
    ) {
    }

    /** @return string the conversation, new, filed in the project */
    public function open(string $runId, string $name, WorkFolderEntity $project, UserEntity $person): string
    {
        $conversation = new ConversationEntity($project->getWorkspace(), $person);
        $conversation->setTitle(new Title(mb_substr(__('Process') . ' · ' . $name, 0, 120)));
        $conversation->setWorkFolder($project);
        $this->items->add($conversation);
        $this->em->flush();
        $this->post((string) $conversation->getId(), $runId, $name, $project);

        return (string) $conversation->getId();
    }

    /**
     * A question and its answer at the end of the person's conversation, opened in the project when there is none
     * (22/11: someone follows an Agent another person launched, where the Chat answers the rest).
     *
     * @return string the conversation
     */
    public function answer(?string $conversationId, string $title, string $question, string $answer, WorkFolderEntity $project, UserEntity $person): string
    {
        $conversation = $conversationId !== null ? $this->items->ofId(new Id($conversationId)) : null;
        if (!$conversation instanceof ConversationEntity) {
            $conversation = new ConversationEntity($project->getWorkspace(), $person);
            $conversation->setTitle(new Title(mb_substr($title, 0, 120)));
            $conversation->setWorkFolder($project);
            $this->items->add($conversation);
        }
        $last = $conversation->getLastMessage();
        $model = $last?->getModel() ?? new Model('workflow');
        $request = MessageEntity::userMessage($conversation, new PartCollection([new TextPart($question)]), $person, $model, new CreditCount(0), $last);
        MessageEntity::assistantMessage($conversation, new PartCollection([new TextPart($answer)]), $request, new CreditCount(0), $model);
        $this->em->flush();

        return (string) $conversation->getId();
    }

    /** Whether the conversation is still there, and the person's. */
    public function isOf(string $conversationId, UserEntity $person): bool
    {
        try {
            $conversation = $this->items->ofId(new Id($conversationId));
        } catch (\Throwable) {
            return false;
        }

        return $conversation instanceof ConversationEntity && $conversation->getUser()->getId()->equals($person->getId());
    }

    /** The card of a run, at the end of a conversation: a line saying it started, then the card the Chat reads. */
    public function post(string $conversationId, string $runId, string $name, WorkFolderEntity $project): void
    {
        $conversation = $this->items->ofId(new Id($conversationId));
        if (!$conversation instanceof ConversationEntity) {
            return;
        }
        $last = $conversation->getLastMessage();
        $model = $last?->getModel() ?? new Model('workflow');
        $request = MessageEntity::userMessage(
            $conversation,
            new PartCollection([new TextPart(__('Process') . ' · ' . $name)]),
            $conversation->getUser(),
            $model,
            new CreditCount(0),
            $last,
        );
        MessageEntity::assistantMessage($conversation, new PartCollection([
            new ToolPart('workflow-' . $runId, WorkflowTool::KEY, ['action' => 'launch'], 'result', (string) json_encode([
                'status' => 'launched',
                'run' => ['id' => $runId, 'name' => $name, 'folder_id' => (string) $project->getId(), 'project' => $project->getName()],
            ], JSON_UNESCAPED_UNICODE)),
        ]), $request, new CreditCount(0), $model);
        $this->em->flush();
    }

    /**
     * Posts a concise, WhatsApp-style colleague handoff or Agent deliverable message into
     * the process conversation (without a synthetic user bubble). Optional speaker identity
     * (e.g. `{ name: 'Lecteur de brief', role: 'agent' }`), Claude-style deliverable cards,
     * and server-verified follow-up actions render directly inside the conversation flow.
     *
     * @param list<array<string, mixed>> $followUps
     * @param list<array{id: string, title: string, subtitle?: string, href?: string}> $deliverables
     * @param array{name: string, role?: string}|null $speaker
     */
    public function note(
        string $conversationId,
        string $text,
        array $followUps = [],
        array $deliverables = [],
        ?array $speaker = null,
    ): void {
        $clean = trim($text);
        if ($clean === '' && $deliverables === []) {
            return;
        }
        $conversation = $this->items->ofId(new Id($conversationId));
        if (!$conversation instanceof ConversationEntity) {
            return;
        }
        $last = $conversation->getLastMessage();
        if ($last === null) {
            return;
        }
        $model = $last->getModel() ?? new Model('workflow');
        $parts = [];
        if ($clean !== '') {
            $parts[] = new TextPart($clean);
        }
        if ($followUps !== []) {
            $parts[] = new ToolPart(
                'followups-' . bin2hex(random_bytes(4)),
                SuggestFollowUpsTool::KEY,
                [],
                'result',
                SuggestFollowUpsTool::buildPayload($followUps),
            );
        }
        $message = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection($parts),
            $last,
            new CreditCount(0),
            $model,
        );
        $message->addMeta('process_handoff', true);
        if ($speaker !== null && trim((string) ($speaker['name'] ?? '')) !== '') {
            $message->addMeta('speaker', [
                'name' => trim((string) $speaker['name']),
                'role' => trim((string) ($speaker['role'] ?? 'agent')) ?: 'agent',
            ]);
        }
        if ($deliverables !== []) {
            $message->addMeta('deliverables', array_values($deliverables));
        }
        $this->em->flush();
    }

    /**
     * Records a user's process validation (task marked done, choice picked, approval/refusal,
     * delegation, client answer, etc.) as a permanent chronological user reply bubble in the
     * WhatsApp thread, quoting the exact step/question it answered so nothing is lost 10 years later.
     */
    public function userValidation(
        string $conversationId,
        UserEntity $user,
        string $text,
        ?string $quote = null,
    ): void {
        $clean = trim($text);
        if ($clean === '') {
            return;
        }
        $conversation = $this->items->ofId(new Id($conversationId));
        if (!$conversation instanceof ConversationEntity) {
            return;
        }
        $last = $conversation->getLastMessage();
        $model = $last?->getModel() ?? new Model('workflow');
        $cleanQuote = $quote !== null ? trim($quote) : '';
        $message = MessageEntity::userMessage(
            $conversation,
            new PartCollection([new TextPart($clean)]),
            $user,
            $model,
            new CreditCount(0),
            $last,
            null,
            $cleanQuote !== '' ? new Quote($cleanQuote) : null,
        );
        $message->addMeta('process_user_action', true);
        $this->em->flush();
    }

    /** Backwards-compatible alias for recording a choice answer in the conversation. */
    public function userChoice(string $conversationId, UserEntity $user, string $label, ?string $quote = null): void
    {
        $this->userValidation($conversationId, $user, $label, $quote);
    }

    /**
     * Posts a whisper-quiet WhatsApp-style chronological system event line (like a completed
     * automatic step, subfolder creation, skipped step, reassignment, or stopped process)
     * so the complete audit trail remains crystal clear in the conversation history.
     */
    public function timelineEvent(string $conversationId, string $text, string $icon = 'ti-check'): void
    {
        $clean = trim($text);
        if ($clean === '') {
            return;
        }
        $conversation = $this->items->ofId(new Id($conversationId));
        if (!$conversation instanceof ConversationEntity) {
            return;
        }
        $last = $conversation->getLastMessage();
        if ($last === null) {
            return;
        }
        $model = $last->getModel() ?? new Model('workflow');
        $message = MessageEntity::assistantMessage(
            $conversation,
            new PartCollection([new TextPart($clean)]),
            $last,
            new CreditCount(0),
            $model,
        );
        $message->addMeta('process_handoff', true);
        $message->addMeta('timeline_event', true);
        $message->addMeta('timeline_icon', $icon);
        $this->em->flush();
    }
}
