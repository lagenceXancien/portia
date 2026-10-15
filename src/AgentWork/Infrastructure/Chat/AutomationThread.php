<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart, ToolPart};
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Chaque exécution d'une routine a sa propre conversation, comme une session
 * de Claude : une ligne « Routine » puis la carte de l'Agent, la même que
 * lorsque le chat le mobilise. Le travail et ses livrables s'y affichent, et
 * la personne y poursuit l'échange.
 */
final class AutomationThread
{
    public function __construct(
        private MissionStore $store,
        private LibraryItemRepositoryInterface $items,
        private EntityManagerInterface $em,
        private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null,
    ) {}

    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }

    /**
     * La conversation d'une exécution, ouverte avant son départ pour que le
     * travail s'y rattache. Une exécution rejouée retrouve la sienne.
     */
    public function open(array $trigger, WorkspaceEntity $workspace, UserEntity $user, string $key): string
    {
        $existing = $this->store->byKey('routine_conversation', $trigger['workspace_id'], $key);
        if ($existing) { return (string) $existing['payload']['conversation_id']; }

        $label = (string) ($trigger['payload']['label'] ?? '') ?: (string) $trigger['payload']['mission']['prompt'];
        $when = (new \DateTimeImmutable('now', new \DateTimeZone((string) ($trigger['payload']['timezone'] ?? 'UTC'))))->format('d/m H:i');
        $conversation = new ConversationEntity($workspace, $user);
        $conversation->setTitle(new Title(mb_substr($label, 0, 80) . ' · ' . $when));
        $conversation->addMeta('routine_id', $trigger['id']);
        $this->items->add($conversation);
        $this->em->flush();

        $this->store->create('routine_conversation', $trigger['workspace_id'], $trigger['owner_id'], $key,
            ['conversation_id' => (string) $conversation->getId()], $trigger['id'], 'done');

        return (string) $conversation->getId();
    }

    public function announce(array $trigger, array $mission): void
    {
        $conversationId = $mission['payload']['conversation_id'] ?? $trigger['payload']['mission']['conversation_id'] ?? null;
        if (!is_string($conversationId) || $conversationId === '') { return; }
        // Une exécution rejouée (reprise du déclencheur) ne s'annonce qu'une fois.
        if ($this->store->byKey('automation_post', $mission['workspace_id'], $mission['id'])) { return; }

        try { $conversation = $this->items->ofId(new Id($conversationId)); }
        catch (\Throwable) { return; }
        if (!$conversation instanceof ConversationEntity) { return; }

        $last = $conversation->getLastMessage();
        $model = $last?->getModel() ?? new Model('agent');
        $task = (string) $trigger['payload']['mission']['prompt'];
        $label = (string) ($trigger['payload']['label'] ?? '');

        // Appelée par l'API : ce que l'outil externe a envoyé, lisible dans la conversation.
        $prompt = (string) ($mission['payload']['prompt'] ?? '');
        $at = strpos($prompt, \AgentWork\Application\MissionTriggers::API_TEXT);
        $received = $at === false ? '' : trim(substr($prompt, $at + strlen(\AgentWork\Application\MissionTriggers::API_TEXT)));
        $heading = 'Routine · ' . ($label !== '' ? $label : $task) . ($received !== '' ? "\n\n" . $this->text('Text received through the API:', $conversation->getUser()) . "\n" . $received : '');

        $request = MessageEntity::userMessage($conversation, new PartCollection([new TextPart($heading)]),
            $conversation->getUser(), $model, new CreditCount(0), $last);
        $request->addMeta('automation_id', $trigger['id']);
        $agent = (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent');
        $answer = MessageEntity::assistantMessage($conversation, new PartCollection([
            new ToolPart('automation-' . $mission['id'], CallAgentTool::KEY, ['agent_id' => $mission['payload']['configuration']['agent_definition_id'] ?? '', 'task' => $task], 'result',
                json_encode(['status' => 'started', 'mission_id' => $mission['id'], 'agent' => $agent], JSON_UNESCAPED_UNICODE)),
        ]), $request, new CreditCount(0), $model);

        // Le chat relit ce travail au tour suivant, comme ceux qu'il a lancés.
        $work = $conversation->getMeta('agent_work');
        $conversation->addMeta('agent_work', [...(is_array($work) ? $work : []), 'mission:' . $mission['id']]);
        $this->em->flush();

        $this->store->create('automation_post', $mission['workspace_id'], $mission['owner_id'], $mission['id'],
            ['message_id' => (string) $answer->getId(), 'conversation_id' => $conversationId], $mission['id'], 'done');
    }
}
