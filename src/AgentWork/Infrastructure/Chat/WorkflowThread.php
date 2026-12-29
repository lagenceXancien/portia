<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Ai\Application\Services\Titler;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart, ToolPart};
use Ai\Domain\ValueObjects\Quote;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Locale;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Intl\Languages;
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
        private AiServiceFactoryInterface $aiFactory,
        private Titler $titler,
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

    /** A conversation of the project that opens with the person's own request: an Agent's card follows (lot 6). */
    public function ask(string $title, string $words, WorkFolderEntity $project, UserEntity $person): string
    {
        $conversation = new ConversationEntity($project->getWorkspace(), $person);
        $conversation->setTitle(new Title(mb_substr($title, 0, 120)));
        $conversation->setWorkFolder($project);
        $this->items->add($conversation);
        $said = new PartCollection([new TextPart($words)]);
        MessageEntity::userMessage($conversation, $said, $person, new Model('agent'), new CreditCount(0));
        $this->em->flush();

        return (string) $conversation->getId();
    }

    /** Takes back a conversation `ask()` just opened, when no work came of it. */
    public function takeBack(string $conversationId): void
    {
        $conversation = $this->items->ofId(new Id($conversationId));
        $this->items->remove($conversation);
        $this->em->flush();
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
        $model = $last->getModel();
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
        if ($speaker !== null && trim($speaker['name']) !== '') {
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
     * The card of an Agent a process step just started, in the process conversation (essai 15/12): the same card as
     * an Agent the chat calls itself, so its live work, its questions and the person's messages stay in the
     * conversation, and the chat no longer starts a second Agent for the same work. $agentId: the person gave this
     * Agent the work, so their next message is for it; after a process step, it is for the chat.
     */
    public function agentCard(
        string $conversationId,
        string $missionId,
        string $agent,
        string $task,
        ?string $agentId = null,
    ): void {
        $conversation = $this->items->ofId(new Id($conversationId));
        if (!$conversation instanceof ConversationEntity) {
            return;
        }
        $last = $conversation->getLastMessage();
        if ($last === null) {
            return;
        }
        $model = $last->getModel();
        $message = MessageEntity::assistantMessage($conversation, new PartCollection([
            new ToolPart('agent-' . $missionId, CallAgentTool::KEY, array_filter([
                'task' => mb_substr(trim($task), 0, 2000), 'agent_id' => $agentId,
            ]), 'result', (string) json_encode([
                'status' => 'started', 'mission_id' => $missionId, 'agent' => $agent,
            ], JSON_UNESCAPED_UNICODE)),
        ]), $last, new CreditCount(0), $model);
        $message->addMeta('process_handoff', true);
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
        $model = $last->getModel();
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

    /**
     * Improvises a natural, human WhatsApp-style colleague handoff message (plus an optional
     * concrete follow-up action offer for human tasks) using the fast completion model grounded
     * in the real recent conversation and project context. Never sounds like a canned workflow template.
     *
     * @param array<string, mixed> $context
     * @return array{message: string, helper_label?: string, helper_prompt?: string, confirm?: bool, option?: int}|null
     */
    public function composeColleagueHandoff(string $conversationId, array $context, UserEntity $reader): ?array
    {
        try {
            $conversation = $this->items->ofId(new Id($conversationId));
            if (!$conversation instanceof ConversationEntity) {
                return null;
            }
            $transcript = $this->recentTranscript($conversation, 14);
            $earlier = $this->earlierWords($conversation, 14);
            $languageName = $this->resolveLanguageName($reader);
            $speaker = trim((string) ($context['speaker'] ?? '')) ?: 'Portia';
            $currentUserName = trim($reader->getFirstName()->value . ' ' . $reader->getLastName()->value);

            $system = <<<PROMPT
You are {$speaker}, a sharp, warm human teammate inside a live team group chat (like WhatsApp or Slack) working alongside {$currentUserName} on their project.
Write strictly in {$languageName}.

Voice & style rules (MANDATORY):
- Speak directly to {$currentUserName}. NEVER address {$currentUserName} by another teammate's name, and
  NEVER talk about {$currentUserName} in the third person (e.g. if {$currentUserName} was just assigned or
  designated, say they take the lead, or that it is for them, NEVER "Super choix pour {$currentUserName}, il...").
- Speak exactly like a real colleague in everyday work: natural, clear, direct, conversational.
- Tone: calm and professional, like a senior colleague at work. No exclamation marks, no cheering or praise (never « Super », « Top », « Parfait », « Génial », « C'est super », « Super nouvelle »), no emojis. State facts and what comes next.
- Register (21/12, same rule as the chat's own answers): always the polite « you » (« vous »), even when
  the person writes familiarly. Use the familiar one (« tu ») only if recent_conversation shows the person
  explicitly asked for it.
- NEVER talk like software, a workflow engine, or a robotic form template.
- FORBIDDEN stiff phrases: "Prochaine étape pour...", "Réaliser « ... »", "À vous de jouer", "Étape suivante prête pour vous", "Une fois terminé, marquez la tâche comme terminée pour passer à...".
- NEVER repeat the step title twice.
- NEVER ask for something `recent_conversation` or `known_answers` already gives, and NEVER ask for work already done there (a mail already written, a document already filed): say it is there and what remains, which may only be their confirmation.
- Said ahead (18/12): when recent_conversation or earlier_from_the_person (their own older messages, oldest
  first; a later message wins over an older one) shows the person already gave their decision or answer for
  `current_step_to_do_now` (often in a message about an earlier step), do not ask for it again: recall it in
  a few words and ask only whether it still holds. Then return "confirm": true.
- When `options` are given and `known_answers` already holds one of them (an answer given at launch), do not
  ask the question as if it were new: recall that answer and ask only whether it still holds.
- When a step comes back after a refusal (« Refusé : … »), and Portia made what was refused, offer to redo it with that reason. Never hand the work back to the person.
- Dates: today is given in `today`. A meeting or a deadline said for later is still to come, never done.
- Announce only what happened. A step that opens is not a step done.
- `last_step` says how the step before this one ended. When its `ended` is "ticked", someone only marked it as done:
  nobody checked its content. Say it is noted as done (« c'est noté comme fait »), and NEVER tell what it was
  about as a fact (never « le devis est parti », « la réunion s'est bien passée », « le client a reçu… »),
  nor any result of it, nor that a document came out of it and can be opened.
  The same holds for `steps_only_ticked`. What `recent_conversation` shows as really done may be told.
- Ground your message in the REAL recent conversation (the client/prospect name, what the user just clicked or said, what was missing or just found in the report).
- Keep it short and breathable: 2 to 3 crisp natural sentences max. No headings, no bullet lists, no meta-commentary.
- CRITICAL — NEVER confuse `current_step_to_do_now` with `after_this_step_completes`! Always address `current_step_to_do_now` as what needs to happen RIGHT NOW; only mention `after_this_step_completes` briefly as what follows once this step is done.
- If event is "human_task": guide even a first-time user effortlessly in 2-3 natural sentences:
  1) Briefly acknowledge what just happened, as `last_step` allows.
  2) Clearly tell them what was just opened for them (or for `assigned_to` if someone else) and what concretely is expected NOW (`current_step_to_do_now`, respecting `current_step_kind`: task, meeting, document, client reply, approval, designate, share tasks, ask, present).
  3) State the unambiguous way to wrap it up so the team moves on (e.g. for `task`: just tell you here in the conversation once it is done (the task's button works too); for `meeting`: hold or transcribe the meeting, then tell you here it was held; for `document` with `has_prepared_document: true`: open the prepared document to complete it; for `document` with `has_prepared_document: false`: NO document exists yet — NEVER tell them to "open the document", instead tell them they can draft/file it right here with you or add it into the project folder so the step validates automatically; for `client` / `designate` / `approval` without mail: click the option right below; for `approval` with mail: open the task to review and send; for `share` / `ask` / `present`: open the task to submit).
- If event is "choice": naturally ask the decision question in context so the clickable options right underneath read effortlessly.
- If event is "agent_done": share your crisp real takeaway from the report in your own voice (mentioning the full report attached right below), and if a next human step/decision is attached, transition naturally into `current_step_to_do_now`.
- If event is "blocked": say in one plain sentence why it stopped, from `detail` (never « blocage technique »).
  When `detail` asks the person for something, ask for it so you can resume right away. When only someone
  else can lift it (an admin, a service account), say who must act, do not suggest trying again before
  that, and offer what you can do with the person meanwhile (20/12).
- If event is "process_done": say in 1-2 sentences that the process has reached its end. The steps of
  `steps_only_ticked` were noted as done, not checked: if there are any, say so;
  if none, do not speak of it. Never claim that everything is filed, sent or
  validated; the project folder holds what was put there.

Return ONLY valid raw JSON (no markdown code fences):
{"message": "...", "helper_label": "...", "helper_prompt": "...", "confirm": false, "option": null}
- "option" (optional, ONLY when `options` is given): the 0-based index of the option that `report_summary`,
  `known_answers` or the person's own words clearly lead to (a report that finds the brief incomplete leads to
  « Incomplet »); null when nothing settles it.
- "confirm" (optional): true only under the « Said ahead » rule. helper_label then names the decision itself
  (e.g. « Confirmer : 360, seul, sans prestataire ») and helper_prompt gives it as the person's own answer.
- "message" (required): the natural teammate message.
- "helper_label" (optional, ONLY when `offer_helper` is true): a short concrete 4-8 word offer in {$languageName} specifically helping with `current_step_to_do_now` (NEVER about `after_this_step_completes`), e.g. "Structurer la proposition de budget pour Maison Solène".
- "helper_prompt" (optional, paired with helper_label): the exact user prompt to send in {$languageName} if they click helper_label, strictly about `current_step_to_do_now`.
PROMPT;

            $payload = [
                'current_user_name' => $currentUserName,
                'today' => date('Y-m-d'),
                'recent_conversation' => $transcript,
                'earlier_from_the_person' => $earlier,
                'handoff_context' => array_filter($context, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []),
            ];

            $candidates = [$this->titler->getModel()];
            $lastModel = $conversation->getLastMessage()?->getModel();
            if ($lastModel !== null && $lastModel->value !== '' && $lastModel->value !== 'workflow' && $lastModel->value !== $candidates[0]->value) {
                $candidates[] = $lastModel;
            }
            $response = null;
            foreach ($candidates as $model) {
                try {
                    /** @var TextCompletionServiceInterface $service */
                    $service = $this->aiFactory->create(TextCompletionServiceInterface::class, $model);
                    $response = $service->complete(
                        $model,
                        $system,
                        (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        380,
                    );
                    if (trim((string) $response->text) !== '') {
                        break;
                    }
                } catch (\Throwable $modelError) {
                    error_log('colleague handoff model ' . $model->value . ': ' . $modelError->getMessage());
                }
            }
            if ($response === null) {
                return null;
            }

            $raw = trim((string) $response->text);
            if ($raw === '') {
                return null;
            }
            $raw = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', $raw) ?? $raw;
            $decoded = json_decode(trim($raw), true);
            if (is_array($decoded) && is_string($decoded['message'] ?? null) && trim($decoded['message']) !== '') {
                $result = ['message' => trim($decoded['message'])];
                $hLabel = trim((string) ($decoded['helper_label'] ?? ''));
                $hPrompt = trim((string) ($decoded['helper_prompt'] ?? ''));
                if ($hLabel !== '' && $hPrompt !== '') {
                    $result['helper_label'] = mb_substr($hLabel, 0, 90);
                    $result['helper_prompt'] = mb_substr($hPrompt, 0, 400);
                    $result['confirm'] = ($decoded['confirm'] ?? false) === true;
                }
                if (is_int($decoded['option'] ?? null)) {
                    $result['option'] = $decoded['option'];
                }

                return $result;
            }

            // Graceful fallback if the model replied with plain prose instead of JSON.
            $plain = trim($raw, " \t\n\r\"'");
            if ($plain !== '' && !str_starts_with($plain, '{')) {
                return ['message' => $plain];
            }
        } catch (\Throwable $error) {
            error_log('colleague handoff compose: ' . $error->getMessage());
        }

        return null;
    }

    /** @return list<string> */
    private function recentTranscript(ConversationEntity $conversation, int $limit): array
    {
        $turns = [];
        $cur = $conversation->getLastMessage();
        while ($cur !== null && count($turns) < $limit) {
            $text = $this->plainTextOf($cur);
            if ($text !== '') {
                $role = $cur->getRole()->value;
                $speakerMeta = $cur->getMeta('speaker');
                $who = $role === 'user'
                    ? 'User'
                    : (is_array($speakerMeta) && !empty($speakerMeta['name']) ? (string) $speakerMeta['name'] : 'Portia');
                $quote = trim((string) ($cur->getQuote()->value ?? ''));
                $prefix = $quote !== '' ? "{$who} (replying to \"{$quote}\")" : $who;
                $turns[] = $prefix . ': ' . (mb_strlen($text) > 1500 ? rtrim(mb_substr($text, 0, 1497)) . '…' : $text);
            }
            $cur = $cur->getParent();
        }

        return array_reverse($turns);
    }

    /**
     * What the person wrote before the recent turns (18/12), oldest first: all of it, in full, so that a
     * decision given long before its step opens is not asked again. The whole conversation is read: its
     * messages are loaded at once with the last one, so this costs no query.
     *
     * @return list<string>
     */
    private function earlierWords(ConversationEntity $conversation, int $recent): array
    {
        // ponytail: nothing bounds the request; a model that refuses it leaves the plain hand-off text
        // (measured 18/12: past a million tokens). Summarize the oldest messages if that ever weighs.
        $older = [];
        for ($cur = $conversation->getLastMessage(); $cur !== null; $cur = $cur->getParent()) {
            $text = $this->plainTextOf($cur);
            if ($text === '') {
                continue;
            }
            if ($recent > 0) {
                --$recent;
            } elseif ($cur->getRole()->value === 'user') {
                $older[] = $text;
            }
        }

        return array_reverse($older);
    }

    private function plainTextOf(MessageEntity $message): string
    {
        $chunks = [];
        foreach ($message->getParts()->toArray() as $part) {
            if (($part['type'] ?? null) === 'text') {
                $t = trim((string) ($part['text'] ?? $part['content'] ?? ''));
                if ($t !== '') {
                    $chunks[] = $t;
                }
            }
        }
        if ($chunks !== []) {
            return implode("\n", $chunks);
        }

        return trim((string) ($message->getContent()->value ?? ''));
    }

    private function resolveLanguageName(UserEntity $reader): string
    {
        $raw = trim((string) ($reader->getLanguage()->value ?? ''));
        if ($raw === '') {
            return 'French';
        }
        $code = Locale::getPrimaryLanguage($raw);
        if ($code && Languages::exists($code)) {
            return Languages::getName($code, 'en');
        }

        return 'French';
    }
}
