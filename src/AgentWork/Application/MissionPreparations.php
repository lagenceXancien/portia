<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
/** Private navigation handoff: never copies an entire conversation. */
final class MissionPreparations
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private ?AgentDefinitions $agents = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }
    public function create(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user);
        $sources = $input['sources'] ?? []; $origin = []; $conversationId = null; $conversationContext = '';
        if (!is_array($sources) || count($sources) > 50) { throw new MissionException('invalid_mission_sources', 422); }
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if (strlen($prompt) > 100000) { throw new MissionException('invalid_mission_prompt', 422); }
        if (!empty($input['conversation_id'])) {
            $conversationId = (string) $input['conversation_id'];
            $origin = [['type' => 'library_item', 'id' => $conversationId]];
            $conversation = $this->access->sources($origin, $workspace, $user)[0];
            if (!$conversation instanceof \Ai\Domain\Entities\ConversationEntity) { throw new MissionException('conversation_not_found', 404); }
            // Depuis le chat, l'Agent reçoit déjà le fil récent dans ses consignes.
            // Une conversation n'est pas un document : en source, il tentait de
            // la lire, échouait, et le racontait.
            if (($input['origin'] ?? null) === 'chat') { $origin = []; }
            $lastUser = null;
            foreach ($conversation->getMessages() as $message) { if ($message->getRole() === \Ai\Domain\ValueObjects\MessageRole::USER) $lastUser = $message; }
            if ($prompt === '' && $lastUser) { $prompt = mb_substr($lastUser->getText() ?? '', 0, 25000); }
            $conversationContext = $this->conversationContext($conversation);
        }
        // Le dossier de la conversation ne s'ajoute jamais silencieusement :
        // le dossier affiché et confirmé dans la modal est le seul transmis.
        $sources = array_values(array_unique([...$origin, ...$sources], SORT_REGULAR));
        $resolved = $this->access->sources($sources, $workspace, $user); $proposed = [];
        foreach ($resolved as $index => $entity) {
            $title = method_exists($entity, 'getTitle') ? $entity->getTitle() : (method_exists($entity, 'getName') ? $entity->getName() : null);
            if (is_object($title)) { $title = $title->value ?? null; }
            // The server names the source the user is about to authorize.
            $isConversation = $conversationId !== null && ($sources[$index]['type'] ?? null) === 'library_item'
                && ($sources[$index]['id'] ?? null) === $conversationId;
            $proposed[] = array_replace($sources[$index], ['label' => $isConversation ? $this->text('Current conversation', $user) : ($title ?: $this->text('Selected source', $user))]);
        }
        $agent = null;
        if (isset($input['agent_id'])) {
            if (!$this->agents || !is_string($input['agent_id']) || $input['agent_id'] === '') { throw new MissionException('agent_not_available', 422); }
            $definition = $this->agents->resolveForMission($input['agent_id'], $workspace, $user);
            $agent = [
                'id' => $definition['id'], 'revision' => $definition['revision'],
                'name' => $definition['definition']['name'], 'provider' => $definition['definition']['provider'],
                'model' => $definition['definition']['model'],
                'description' => (string) ($definition['definition']['description'] ?? ''),
                'execution_fingerprint' => $definition['execution_profile']['components_fingerprint'],
            ];
            // Ce que la carte annonce avant le lancement, et le plafond par défaut.
            $estimate = self::estimate($definition, $prompt, $this->store);
        }
        // Le budget que la personne a donné, en crédits : jamais au-delà de ce que son espace peut engager.
        $cap = isset($input['credit_cap']) ? self::cap($input['credit_cap'], $workspace) : null;
        $authorization = $agent !== null
            ? AgentDefinitions::authorizationMode($definition['definition'], $input['authorization_mode'] ?? null, false)
            : AuthorizationMode::accept($input['authorization_mode'] ?? null);
        // Asked from a page's chat (e24): the Agent may read and write that page, read here with the person's rights.
        $page = MissionTools::pageOf(['payload' => ['document_id' => $input['document_id'] ?? null]]);
        if ($page !== null) { $this->access->sources([['type' => 'library_item', 'id' => $page]], $workspace, $user); }
        $payload = ['prompt' => $prompt, 'proposed_sources' => $proposed, 'sources' => $sources, 'conversation_id' => $conversationId, 'conversation_context' => $conversationContext, 'agent' => $agent,
            'authorization_mode' => $authorization, 'estimated_credits' => $estimate ?? null, 'credit_cap' => $cap, 'origin' => ($input['origin'] ?? null) === 'chat' ? 'chat' : 'manual',
            'fingerprint' => MissionStore::fingerprint([$input, $agent, $authorization]), 'expires_at' => time() + 3600]
            + (is_array($input['studio_brief'] ?? null) ? ['studio_brief' => $input['studio_brief']] : [])
            + ($page !== null ? ['document_id' => $page] : []);
        $row = $this->store->create('preparation', (string) $workspace->getId(), (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: 'active');
        if ($row['payload']['fingerprint'] !== $payload['fingerprint']) { throw new MissionException('idempotency_payload_mismatch'); }
        $row['next_at'] = $row['payload']['expires_at']; $row = $this->store->save($row); $this->store->indexDependencies($row);
        // Les liens historiques ne demandent que l'identifiant ; conserver ce
        // contrat évite de faire dépendre leurs clients d'un agent inexistant.
        return $agent === null ? ['id' => $row['id']] : $this->present($row, $workspace);
    }
    public function read(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user); $row = $this->store->get($id, (string) $workspace->getId());
        if ($row['kind'] !== 'preparation' || $row['owner_id'] !== (string) $user->getId() || $row['payload']['expires_at'] <= time()) { throw new MissionException('preparation_unavailable', 404); }
        $this->access->sources($row['payload']['sources'], $workspace, $user);
        return $this->present($row, $workspace);
    }

    /** A proposal can only be launched exactly as it was shown. */
    public function launch(string $id, WorkspaceEntity $workspace, UserEntity $user, array $input, string $key, MissionService $missions): array
    {
        if (($input['accepted'] ?? false) !== true) { throw new MissionException('mission_confirmation_required', 422); }
        $row = $this->record($id, $workspace, $user);
        if ($row['status'] === 'used') { return $this->store->get((string) $row['payload']['mission_id'], (string) $workspace->getId()); }
        if ($row['status'] === 'cancelled') { throw new MissionException('preparation_cancelled', 409); }
        $proposal = $row['payload'];
        $agent = $proposal['agent'] ?? null;
        if (!is_array($agent) || !$this->agents) { throw new MissionException('agent_not_available', 422); }
        $current = $this->agents->resolveForMission((string) $agent['id'], $workspace);
        if ((int) $agent['revision'] !== $current['revision']
            || !hash_equals((string) $agent['execution_fingerprint'], (string) $current['execution_profile']['components_fingerprint'])) {
            throw new MissionException('preparation_changed', 409);
        }
        // Recheck the selected sources at the last possible moment. Their
        // labels are presentation-only; their identifiers remain authoritative.
        $this->access->sources($proposal['sources'], $workspace, $user);
        // Un plafond signé, jamais une tranche qui s'étend seule : le montant
        // choisi sur la carte, sinon celui de la proposition, sinon l'estimation affichée.
        // Sans carte ni montant (26/09) : personne n'a rien signé, la tranche
        // s'étend alors d'elle-même dans le solde de l'espace (MissionService).
        $auto = ($input['auto_budget'] ?? false) === true && !isset($input['credit_cap']);
        $cap = $auto ? null : self::cap($input['credit_cap'] ?? self::proposedCap($proposal, $workspace), $workspace);
        $mission = $missions->create($workspace, $user, [
            'agent_id' => $agent['id'], 'prompt' => $proposal['prompt'], 'sources' => $proposal['sources'],
            'authorization_mode' => $proposal['authorization_mode'], 'conversation_id' => $proposal['conversation_id'] ?? null,
            'conversation_context' => $proposal['conversation_context'] ?? '', 'preparation_id' => $id,
        ] + ($auto ? [] : ['credit_cap' => $cap, 'accept_credit_cap' => true]) + (isset($proposal['studio_brief']) ? ['studio_brief' => $proposal['studio_brief']] : [])
            + (isset($proposal['document_id']) ? ['document_id' => $proposal['document_id']] : []), 'proposal:' . $id, ($proposal['origin'] ?? 'manual') === 'chat' ? 'chat' : 'manual');
        $row['status'] = 'used';
        $row['payload']['mission_id'] = $mission['id'];
        try { $this->store->save($row, 'preparation.launched', ['actor_id' => (string) $user->getId()]); }
        catch (MissionException $error) {
            // Deux clics concurrents peuvent arriver avec deux clés HTTP. La
            // mission, elle, porte la clé stable de la proposition ; relire
            // l'autre consommation au lieu de créer une seconde demande.
            if ($error->reason !== 'concurrent_update_retry') { throw $error; }
            $current = $this->record($id, $workspace, $user);
            if ($current['status'] !== 'used') { throw $error; }
            return $this->store->get((string) $current['payload']['mission_id'], (string) $workspace->getId());
        }
        return $mission;
    }

    /**
     * « Annuler » sur la carte du chat : la proposition ne peut plus être lancée,
     * sur aucun appareil (22/09 : l'annulation ne vivait que dans le navigateur).
     */
    public function cancel(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $row = $this->record($id, $workspace, $user);
        if ($row['status'] === 'used') { throw new MissionException('preparation_already_launched', 409); }
        if ($row['status'] !== 'cancelled') {
            $row['status'] = 'cancelled';
            $row = $this->store->save($row, 'preparation.cancelled', ['actor_id' => (string) $user->getId()]);
        }
        return $this->present($row, $workspace);
    }

    private function record(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user); $row = $this->store->get($id, (string) $workspace->getId());
        if ($row['kind'] !== 'preparation' || $row['owner_id'] !== (string) $user->getId() || ($row['payload']['expires_at'] ?? 0) <= time()) {
            throw new MissionException('preparation_unavailable', 404);
        }
        if (!in_array($row['status'], ['active', 'used', 'cancelled'], true)) { throw new MissionException('preparation_unavailable', 404); }
        return $row;
    }

    /**
     * Le coût estimé d'un travail de cet Agent pour cette consigne, en crédits :
     * dès trois travaux réussis, le plus haut de ses dix derniers coûts réels
     * (il sert aussi de budget par défaut dans le chat : la médiane arrêterait
     * au plafond un travail sur deux) ; avant, le calcul sur ses tarifs.
     */
    public static function estimate(array $definition, string $prompt, ?MissionStore $store = null): float
    {
        $costs = $store ? $store->recentAgentCosts((string) ($definition['id'] ?? '')) : [];
        if (count($costs) >= 3) { return max($costs); }
        $profile = $definition['execution_profile']['profile'];
        return \Ai\Infrastructure\Services\CostCalculator::estimateAgentMission($profile['credits'] ?? [],
            strlen($prompt) + strlen((string) ($profile['instructions'] ?? '')) + strlen((string) $definition['definition']['instructions']),
            ($profile['environment']['type'] ?? 'none') === 'openai_hosted');
    }

    /** Un budget en crédits : positif, et couvert par ce que l'espace peut encore engager. */
    public static function cap(mixed $value, WorkspaceEntity $workspace): float
    {
        $available = MissionBilling::available($workspace);
        if ($available !== null && $available < 0.0001) { throw new MissionException('insufficient_credits', 402); }
        $cap = filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($cap === false || !is_finite($cap) || $cap <= 0) { throw new MissionException('invalid_credit_cap', 422); }
        if ($available !== null && $cap > $available) { throw new MissionException('credit_cap_exceeds_balance', 402); }
        return $cap;
    }

    /** Le budget donné dans la demande, sinon l'estimation telle que la carte l'affiche, bornée au solde. */
    private static function proposedCap(array $payload, WorkspaceEntity $workspace): ?float
    {
        if (isset($payload['credit_cap'])) { return (float) $payload['credit_cap']; }
        if (!isset($payload['estimated_credits'])) { return null; }
        $available = MissionBilling::available($workspace);
        $estimate = (float) ceil((float) $payload['estimated_credits']);
        return $available === null ? $estimate : min($estimate, $available);
    }

    private function present(array $row, WorkspaceEntity $workspace): array
    {
        return ['id' => $row['id'], 'prompt' => $row['payload']['prompt'], 'sources' => $row['payload']['proposed_sources'],
            'agent' => $row['payload']['agent'], 'conversation_id' => $row['payload']['conversation_id'] ?? null, 'authorization_mode' => $row['payload']['authorization_mode'],
            'estimated_credits' => $row['payload']['estimated_credits'] ?? null, 'mission_id' => $row['payload']['mission_id'] ?? null,
            'credit_cap' => self::proposedCap($row['payload'], $workspace), 'available_credits' => MissionBilling::available($workspace),
            'expires_at' => $row['payload']['expires_at'], 'status' => $row['status']];
    }

    private function conversationContext(\Ai\Domain\Entities\ConversationEntity $conversation): string
    {
        $last = $conversation->getLastMessage();
        if ($last === null) {
            return '';
        }

        $walker = new \Ai\Application\Services\Context\ConversationBranchWalker();
        $walk = $walker->walk($last, $conversation->getCompactionSnapshots());

        $parts = [];
        if ($walk->checkpoint !== null && trim($walk->checkpoint->summaryText) !== '') {
            $parts[] = "Résumé de la partie antérieure de la conversation :\n" . trim($walk->checkpoint->summaryText);
        }

        foreach (array_slice($walk->messagesAfterCheckpoint, -30) as $message) {
            $text = trim((string) ($message->getText() ?? ''));
            if ($text === '') { continue; }
            $role = $message->getRole() === \Ai\Domain\ValueObjects\MessageRole::USER ? 'Utilisateur' : 'Assistant';
            $parts[] = $role . ' : ' . $text;
        }

        return mb_substr(implode("\n\n", $parts), -16000);
    }
}
