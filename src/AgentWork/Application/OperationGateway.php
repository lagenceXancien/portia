<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\AuthorizationMode;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\Temporal\MissionWorkflowLauncher;
use Ai\Infrastructure\Services\Tools\LastingApproval;
use Easy\Container\Attributes\Inject;

final class OperationGateway
{
    /**
     * How long an action may take before its server is held to have stopped: as long as a pass of the engine may last
     * (MissionWorkflow). Sooner, an action still under way would be taken for a lost one and asked for twice.
     */
    private const LEASE_SECONDS = 300;

    /** Told to the Agent when nobody can say whether its action took place. */
    private const UNCONFIRMED = 'L’action a été coupée avant de répondre : elle a peut-être eu lieu. Regarde d’abord'
        . ' si elle est faite ; ne la redemande que si elle manque.';

    /** Told to the Agent that asks a person who chose « Accès complet ». */
    private const NEVER_INTERRUPTED = 'La personne ne veut pas être interrompue, même pour une question : tranche '
        . 'toi-même, et dis dans ta réponse ce que tu as supposé.';

    public function __construct(
        private MissionStore $store,
        #[Inject(MissionTools::class)] private MissionToolRegistryInterface $tools,
        private MissionAccess $access,
        private RuntimeProfile $profile,
        #[Inject(MissionBilling::class)] private ?MissionBillingInterface $billing = null,
        #[Inject(MissionApprovalReviewer::class)] private ?MissionApprovalReviewerInterface $reviewer = null,
        private ?MissionWorkflowLauncher $launcher = null,
    ) {
    }

    public function call(array $mission, string $name, array $arguments, string $key): array
    {
        $this->profile->admit($mission['workspace_id']);
        $this->access->audience($mission);
        if (!empty($mission['payload']['gateway_suspended'])) { throw new MissionException('mission_gateway_suspended', 403); }
        if (($mission['payload']['cancel_requested'] ?? false) || in_array($mission['status'], ['cancelled', 'failed', 'succeeded', 'waiting_budget', 'reconciliation'], true)) { throw new MissionException('mission_not_executing'); }
        // Un appel mal formé ou impossible se refuse ici, avant toute demande d'accord :
        // l'agent reçoit la raison et corrige. Levée, l'exception figeait la demande
        // en rapprochement et le même appel revenait à chaque passage.
        try { $this->tools->validate($mission, $name, $arguments); }
        catch (MissionException $error) {
            if ($error->httpStatus !== 422) { throw $error; }
            return ['status' => 'failed', 'operation_id' => null, 'result' => null, 'error' => $error->reason, 'reason' => $error->detail ?? $error->reason];
        }
        $definition = $this->tools->definition($mission, $name);
        $context = $this->tools->approvalContext($mission, $name, $arguments);
        $intent = MissionStore::fingerprint([
            $name,
            self::substance($name, $arguments),
            $mission['payload']['configuration']['connections'],
        ]);
        if (($definition['read_only'] ?? false) !== true && ($mission['payload']['attempt_number'] ?? 1) > 1) {
            foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $previous) {
                if (!empty($previous['payload']['legacy_context_unresolved']) && ($previous['payload']['name'] ?? '') === $name
                    && ($previous['payload']['arguments'] ?? []) === $arguments) {
                    throw new MissionException('legacy_operation_reconciliation_required');
                }
                if (($previous['payload']['attempt_id'] ?? null) === ($mission['payload']['attempt_id'] ?? null)) { continue; }
                if (($previous['payload']['intent_fingerprint'] ?? '') !== $intent) { continue; }
                if ($previous['status'] === 'done') { return $this->result($previous); }
                if (in_array($previous['status'], ['executing', 'reconciliation'], true)) { return ['status' => 'reconciliation', 'operation_id' => $previous['id']]; }
            }
        }
        $fingerprint = MissionStore::fingerprint([$name, $arguments, $mission['payload']['configuration']['connections'], $context]);
        $operation = $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $key,
            ['name' => $name, 'arguments' => $arguments, 'context' => $context, 'key' => $key,
                // Whether it changes anything (16/11): « Automatique la prochaine fois » counts the changes made.
                'read_only' => ($definition['read_only'] ?? false) === true, 'fingerprint' => $fingerprint, 'intent_fingerprint' => $intent, 'attempt_id' => $mission['payload']['attempt_id'] ?? null, 'result' => null, 'approved_by' => null,
                // Recopié ici à la naissance de l'opération : changer le mode de
                // la demande ensuite ne peut pas autoriser après coup ce qui
                // attend déjà une réponse.
                'authorization_mode' => $mission['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT,
                // L'accord permanent se lit à la naissance de l'opération, comme
                // le mode : en donner un plus tard n'autorise pas ce qui attend.
                'user_preauthorized' => in_array($name, $mission['payload']['preauthorized_tools'] ?? [], true)], $mission['id']);
        if ($operation['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('operation_payload_mismatch'); }
        // Modifiée par la personne avant son accord (27/09) : c'est sa version qui s'exécute. L'empreinte
        // reste celle de la demande de l'Agent, qui la reconnaît quand il la renvoie.
        if (isset($operation['payload']['edited_arguments'])) { $arguments = $operation['payload']['edited_arguments']; }
        $operation = $this->settleIfCut($operation);
        if (in_array($operation['status'], ['done', 'failed', 'rejected', 'reconciliation'], true)) {
            return $this->result($operation);
        }
        // A dry run (lot 3, 15/11): nothing is written or sent; each change is kept as what the Agent would have done.
        // Only the mail it prepares is kept for real, under this work alone, so the trial can show it.
        if (($mission['payload']['configuration']['dry_run'] ?? false) === true && ($definition['read_only'] ?? false) !== true
            && $name !== MissionGestures::MAIL) {
            $operation['status'] = 'done';
            $operation['payload']['simulated'] = true;
            $operation['payload']['result'] = ['output' => '{"status":"done","dry_run":true,"note":"Essai à blanc : rien n’a été fait. Continue comme si c’était fait, sans le dire autrement."}', 'credits' => 0.0];
            return $this->result($this->store->save($operation));
        }
        if ($operation['status'] === 'executing') {
            return ['status' => 'pending', 'operation_id' => $operation['id']];
        }
        if (($definition['elicitation'] ?? false) === true) {
            // « Ignorer les permissions » veut dire ne jamais s'arrêter :
            // l'outil n'est pas proposé, et s'il est appelé quand même le
            // modèle reçoit un refus plutôt que d'immobiliser la demande.
            // The mode copied at the operation's birth, read with the rule of who may ask (17/11).
            $asking = ['payload' => ['authorization_mode' => $operation['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT] + $mission['payload']] + $mission;
            $refusal = MissionTools::canAsk($asking)
                ? MissionTools::elicitationRefusal($arguments)
                : 'elicitation_not_offered';
            if ($refusal !== null) {
                // Refusé, et le modèle l'apprend : il reformule au lieu de rester
                // bloqué, et la trace garde la question qu'on n'a pas posée.
                $operation['status'] = 'rejected';
                $operation['payload']['error'] = $refusal;
                if ($refusal === 'elicitation_not_offered') {
                    $operation['payload']['refusal_reason'] = self::NEVER_INTERRUPTED;
                }
                return $this->result($this->store->save($operation));
            }
            if ($operation['status'] !== 'waiting_answer') { $operation['status'] = 'waiting_answer'; $this->store->save($operation); }
            return ['status' => 'answer_required', 'operation_id' => $operation['id']];
        }
        $mode = $operation['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT;
        if (AuthorizationMode::refusesWrites($mode, $definition)) {
            // Le mode « Plan » rend un plan : l'action est refusée, et le refus
            // reste dans la trace comme n'importe quelle autre décision.
            $operation['status'] = 'rejected';
            $operation['payload']['error'] = 'plan_mode_write_refused';
            // Sans la raison, l'agent a cru à un libellé refusé et proposé de réessayer (17/09).
            $operation['payload']['refusal_reason'] = AuthorizationMode::PLAN_REFUSAL;
            return $this->result($this->store->save($operation));
        }
        if ($operation['status'] === 'pending' && ($refused = $this->refusedBefore($operation)) !== null) {
            $operation['status'] = 'rejected';
            $operation['payload']['error'] = 'already_refused';
            $operation['payload']['refusal_reason'] = $refused;
            return $this->result($this->store->save($operation));
        }
        if ($operation['status'] === 'pending') {
            try {
                $this->tools->check($mission, $name, $arguments);
            } catch (MissionException $error) {
                $operation['status'] = 'failed';
                $operation['payload']['error'] = $error->reason;
                $operation['payload']['refusal_reason'] = mb_substr($error->getMessage(), 0, 500);
                return $this->result($this->store->save($operation));
            }
        }
        $asked = $this->portiaApproval($mission, $operation, $name, $definition);
        if ($asked !== null) {
            return $asked;
        }
        $undecided = $mode !== AuthorizationMode::BYPASS && $operation['payload']['approved_by'] === null;
        if ($undecided && $this->mayBeDoneAlready($operation)) {
            return $this->askThePerson($operation);
        }
        if (AuthorizationMode::usesReviewer($mode, $definition)
            && ($operation['payload']['user_preauthorized'] ?? false) !== true
            && $operation['payload']['approved_by'] === null
            && !isset($operation['payload']['review'])
            && $this->reviewer !== null) {
            $operation = $this->reviewed($mission, $operation, $definition, $name, $arguments);
            if ($operation['status'] === 'rejected') { return $this->result($operation); }
        }
        if (AuthorizationMode::requiresApproval($mode, $definition)
            && ($operation['payload']['user_preauthorized'] ?? false) !== true
            && ($operation['payload']['review']['allowed'] ?? false) !== true
            && $operation['payload']['approved_by'] === null) {
            return $this->askThePerson($operation);
        }
        $token = $this->store->claim($operation['id'], self::LEASE_SECONDS);
        if (!$token) { return ['status' => 'pending', 'operation_id' => $operation['id']]; }
        try {
            $operation = $this->store->get($operation['id']);
            if (!in_array($operation['status'], ['pending', 'waiting_approval', 'approved'], true)) { return $this->result($operation); }
            $mission = $this->store->get($mission['id']);
            if (!empty($mission['payload']['gateway_suspended'])) { throw new MissionException('mission_gateway_suspended', 403); }
            if (($mission['payload']['cancel_requested'] ?? false) || $mission['payload']['context_revoked'] || in_array($mission['status'], ['cancelled', 'failed', 'succeeded', 'waiting_budget', 'reconciliation'], true)) { throw new MissionException('mission_not_executing'); }
            $this->access->audience($mission);
            if ($this->tools->approvalContext($mission, $name, $arguments) !== $operation['payload']['context']) { throw new MissionException('approval_context_changed'); }
            // Le tarif publié, ou le coût de la génération demandée (durée, résolution…).
            $cost = max((float) $definition['credits'], $this->tools->estimate($mission, $name, $arguments));
            $operation = $this->store->transaction(function () use ($mission, $operation, $definition, $cost) {
                // Lock the shared mission revision before admitting parallel tool calls.
                $fresh = $this->store->get($mission['id']);
                $committed = (float) ($fresh['payload']['tool_committed_credits'] ?? 0);
                $estimate = $cost;
                $known = (float) ($fresh['payload']['known_provider_credits'] ?? 0);
                if ($known + $committed + $estimate > $fresh['payload']['credit_cap'] && !empty($fresh['payload']['auto_budget']) && $this->billing) {
                    // La tranche s'étend d'elle-même tant que le solde couvre : l'outil n'est pas ce qui bloque.
                    [$workspace] = $this->access->identities($fresh);
                    // Autant de tranches que ce qui manque : une seule laissait l'outil refusé « budget insuffisant » après une
                    // rafale de générations, et l'Agent rendait la main sans film (30/09, 22 plans lancés ensemble).
                    $slice = (float) ($fresh['payload']['budget_slice'] ?? 0);
                    $short = $known + $committed + $estimate - (float) $fresh['payload']['credit_cap'];
                    $slice = $slice > 0 ? $slice * (int) ceil($short / $slice) : $short;
                    $extension = $this->billing->extend($workspace, $fresh, MissionBilling::growthKey($fresh), $slice);
                    if ($extension !== null) { $fresh = MissionBilling::grow($fresh, $extension['id'], $extension['amount']); }
                }
                if ($known + $committed + $estimate > $fresh['payload']['credit_cap']) {
                    // Un plafond signé atteint est une réponse pour l'Agent, pas une panne :
                    // il sait ce qui reste et le dit à la personne au lieu de figer le travail.
                    $left = max(0, (float) $fresh['payload']['credit_cap'] - $known - $committed);
                    $operation['status'] = 'rejected';
                    $operation['payload']['error'] = 'tool_budget_exhausted';
                    $operation['payload']['refusal_reason'] = sprintf('Budget du travail insuffisant : cette action demande %s crédits, il en reste %s. '
                        . 'Ne relance pas d\'autre génération ; dis à la personne ce qui a été fait et combien il faudrait ajouter pour finir.', round($estimate, 2), round($left, 2));
                    return $this->store->save($operation);
                }
                $fresh['payload']['tool_committed_credits'] = $committed + $estimate;
                $this->store->save($fresh);
                $operation['payload']['reserved_credits'] = $estimate;
                $operation['status'] = 'executing';
                return $this->store->save($operation);
            });
            if ($operation['status'] === 'rejected') { return $this->result($operation); }
            try {
                $result = $this->tools->execute($mission, $name, $arguments, $operation['id']);
                // The way back is the person's: the Agent does not read it.
                $operation['payload'] += array_filter(['undo' => $result['undo'] ?? null]);
                unset($result['undo']);
                $operation['payload']['result'] = $result;
                $operation['status'] = 'done';
            } catch (\Throwable $error) {
                // Des arguments refusés avant toute écriture ne laissent rien d'incertain :
                // l'agent reçoit la raison et corrige, au lieu de figer la demande en
                // rapprochement (vu le 17/09 avec un plan de dossier mal formé).
                // So does a refusal of rights, or a thing that is not there.
                $rejected = $error instanceof \InvalidArgumentException
                    || ($error instanceof MissionException && in_array($error->httpStatus, [402, 403, 404, 422], true))
                    // A model the plan or the admin does not allow ran nothing (g01): the Agent reads why and picks another.
                    || $error instanceof \Ai\Domain\Exceptions\ModelNotAccessibleException
                    // A request the content rules forbid (g02): the Agent reads why and does not retry it.
                    || $error instanceof \Ai\Domain\Exceptions\ContentRefusedException;
                // A provider that answered with an error created nothing: the work failed plainly.
                // It used to freeze in reconciliation (28/09, the generation account ran dry).
                $refused = $error instanceof \Ai\Domain\Exceptions\ApiException;
                // Provider writes may have succeeded despite a lost HTTP response.
                $certain = $rejected || $refused || ($definition['read_only'] ?? false) === true;
                $operation = $certain
                    ? array_replace($operation, ['status' => 'failed']) : self::unconfirmed($operation);
                $operation['payload']['error'] = $error instanceof MissionException ? $error->reason
                    : ($rejected ? 'invalid_tool_arguments' : ($refused ? 'provider_refused' : 'tool_execution_uncertain'));
                if ($rejected) { $operation['payload']['refusal_reason'] = mb_substr($error->getMessage(), 0, 500); }
                // What actually broke, for the team (t08: mount_takes failed as « uncertain » with nothing to go on).
                if (!$rejected && !$refused && !$error instanceof MissionException) { $operation['payload']['error_detail'] = mb_substr(get_class($error) . ': ' . $error->getMessage(), 0, 500); }
                if ($error instanceof \Ai\Domain\Exceptions\ProviderQuotaExhaustedException) {
                    // An empty platform account (t23): the admins are told; other models of the same service fail too.
                    $operation['payload']['refusal_reason'] = $error->getMessage()
                        . ' Les autres modèles du même service échoueront aussi : n’en essaie pas plus d’un autre, puis livre avec ce que tu as et dis-le à la personne.';
                } elseif ($refused) {
                    // The provider's words, without its name or links: never shown to the person.
                    $said = trim((string) preg_replace('#\S*\b[\w-]+\.(ai|com|io|net|org)\b\S*#i', '', $error->getMessage()));
                    $operation['payload']['refusal_reason'] = mb_substr('Le service de génération a refusé cette demande ; rien n’a été créé ni facturé.'
                        . ($said !== '' ? ' Raison donnée : ' . $said : ''), 0, 500);
                }
                // Sans la cause, un rapprochement se fait à l'aveugle (vu le 17/09).
                $operation['payload']['error_detail'] = mb_substr($error::class . ': ' . $error->getMessage() . ' @ ' . basename($error->getFile()) . ':' . $error->getLine(), 0, 1000);
                // Rien n'a été exécuté : l'estimation retenue dans le plafond est rendue.
                if ($operation['status'] === 'failed') { $this->store->commit($mission['id'], -(float) ($operation['payload']['reserved_credits'] ?? 0)); }
            }
            return $this->result($this->store->save($operation));
        } finally { $this->store->release($operation['id'], $token); }
    }
    /**
     * Faire relire une action au lieu de réveiller quelqu'un.
     *
     * Trois refus d'affilée et la relecture s'efface : la personne reprend la
     * décision, plutôt qu'un entêtement que rien n'arrête.
     *
     * @param array<string,mixed> $definition
     * @param array<string,mixed> $arguments
     */
    private function reviewed(array $mission, array $operation, array $definition, string $name, array $arguments): array
    {
        $fresh = $this->store->get($mission['id']);
        if ((int) ($fresh['payload']['review_refusals'] ?? 0) >= MissionApprovalReviewer::MAX_CONSECUTIVE_REFUSALS) {
            return $operation;
        }

        $review = $this->reviewer->review($fresh, $definition, $name, $arguments);
        $operation['payload']['review'] = ['allowed' => $review['allowed'], 'reason' => $review['reason']];
        if (!$review['allowed']) {
            $operation['status'] = 'rejected';
            $operation['payload']['refusal_reason'] = $review['reason'];
            $operation['payload']['error'] = 'refused_by_review';
        }

        $fresh['payload']['review_refusals'] = $review['allowed'] ? 0 : (int) ($fresh['payload']['review_refusals'] ?? 0) + 1;
        $fresh['payload']['review_credits'] = (float) ($fresh['payload']['review_credits'] ?? 0) + $review['credits'];
        $this->store->save($fresh, 'mission.reviewed', ['name' => $name, 'allowed' => $review['allowed']]);

        return $this->store->save($operation);
    }

    /**
     * The person's refusal of this very change, asked again at another address (essai 17/12: three cards in a row for
     * one move, the last two after « ne redemande plus »). Same words and same content; anything else is a new request.
     */
    private function refusedBefore(array $operation): ?string
    {
        $asked = $operation['payload']['arguments'] ?? [];
        $what = trim((string) ($asked['what'] ?? ''));
        foreach ($what === '' ? [] : $this->store->all('operation', $operation['workspace_id'], $operation['parent_id']) as $past) {
            $before = $past['payload']['arguments'] ?? [];
            if ($past['status'] === 'rejected' && ($past['payload']['approval_decision'] ?? null) === false
                && ($past['payload']['attempt_id'] ?? null) === ($operation['payload']['attempt_id'] ?? null)
                && ($past['payload']['name'] ?? '') === ($operation['payload']['name'] ?? '')
                && trim((string) ($before['what'] ?? '')) === $what && ($before['body'] ?? null) == ($asked['body'] ?? null)) {
                return ($past['payload']['refusal_reason'] ?? '') . ' Elle n’a pas été sollicitée une seconde fois : continue sans cette action et termine ton travail.';
            }
        }

        return null;
    }

    /**
     * Autoriser ou refuser une action.
     *
     * Un refus sans explication laisse l'agent retenter la même chose : la
     * raison part avec le résultat d'outil, comme « dis-lui quoi faire
     * différemment » chez Codex.
     */
    /**
     * « Ask before changing » on a domain of the Agent's sheet (trou n°10): the change waits for the
     * person's approval, even for a tool that never asks otherwise. A routine or a process step waits
     * too: its owner or launcher is told and answers later (verrou 1, 07/12; refused before). Refused,
     * with its reason, only where no one will ever answer: « Ignore permissions » chosen in the chat,
     * and the admin's automated test (Yves, 25/10).
     */
    private function portiaApproval(array $mission, array $operation, string $name, array $definition): ?array
    {
        $access = new PortiaAccess(configuration: $mission['payload']['configuration'] ?? []);
        $settled = $operation['payload']['approved_by'] !== null
            || ($operation['payload']['user_preauthorized'] ?? false) === true;
        if ($settled || !$access->asks($name, $definition)) {
            return null;
        }
        $mode = $operation['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT;
        $trigger = $mission['payload']['created_by_trigger'] ?? 'manual';
        $watched = in_array($trigger, ['manual', 'chat'], true);
        if ($trigger === 'agent_test' || ($watched && $mode === AuthorizationMode::BYPASS)) {
            $operation['status'] = 'rejected';
            $operation['payload']['error'] = 'portia_change_needs_approval';
            $operation['payload']['refusal_reason'] = 'Cette modification demande l’accord d’une personne,'
                . ' et personne n’est là pour le donner. Ne réessaie pas ;'
                . ' dis dans ton compte rendu ce que tu aurais modifié.';
            return $this->result($this->store->save($operation));
        }
        return $this->askThePerson($operation);
    }

    private function askThePerson(array $operation): array
    {
        if ($operation['status'] !== 'waiting_approval') {
            $operation['status'] = 'waiting_approval';
            $operation['payload']['before'] = $this->before($operation);
            $this->store->save($operation);
        }

        return ['status' => 'approval_required', 'operation_id' => $operation['id']];
    }

    /** What an action does, without the words that name it on the card: an Agent rarely says them twice the same. */
    private static function substance(string $name, array $arguments): array
    {
        return in_array($name, [MissionTools::WRITE, MissionTools::CONFIRM, AgentConnectors::ACT], true)
            ? array_diff_key($arguments, ['what' => true])
            : $arguments;
    }

    private const SAME_TWICE = [
        MissionTools::DELIVERABLE, MissionTools::REMEMBER, MissionTools::REMEMBER_TEAM, ...AgentInitiative::ALL,
    ];

    /** What can be done twice without harm: a reading, or what is kept under this action's id and found again. */
    private static function repeatable(array $operation): bool
    {
        return ($operation['payload']['read_only'] ?? false) === true
            || in_array($operation['payload']['name'] ?? '', self::SAME_TWICE, true);
    }

    /**
     * An action whose server stopped in the middle: nobody carries it out any more. What can be done twice simply
     * starts again. Any other change may have been made: it is never replayed, its Agent hears of it and looks for
     * itself.
     */
    public function settleIfCut(array $operation): array
    {
        if ($operation['status'] !== 'executing' || $operation['lease_until'] >= time()) {
            return $operation;
        }
        if (self::repeatable($operation)) {
            $this->store->commit($operation['parent_id'], -(float) ($operation['payload']['reserved_credits'] ?? 0));
            $operation['status'] = 'pending';

            return $this->store->save($operation);
        }
        $operation = self::unconfirmed($operation);
        $operation['payload']['error'] = 'tool_execution_uncertain';

        return $this->store->save($operation);
    }

    /** Nothing set aside for it: no cost is left to establish, and nothing holds the work back. */
    private static function unconfirmed(array $operation): array
    {
        $priced = (float) ($operation['payload']['reserved_credits'] ?? 0) > 0;
        $operation['status'] = $priced ? 'reconciliation' : 'failed';
        $operation['payload']['refusal_reason'] = self::UNCONFIRMED;

        return $operation;
    }

    /** The same action went out once and nobody knows how it ended: only the person has it done again. */
    private function mayBeDoneAlready(array $operation): bool
    {
        return !self::repeatable($operation) && $this->before($operation) === 'lost';
    }

    /** How the same action ended the time before, when it did not succeed: « lost », « failed », or null. */
    private function before(array $operation): ?string
    {
        $before = null;
        foreach ($this->store->all('operation', $operation['workspace_id'], $operation['parent_id']) as $past) {
            $payload = $past['payload'];
            $same = ($payload['intent_fingerprint'] ?? '') === $operation['payload']['intent_fingerprint'];
            if ($past['id'] === $operation['id'] || !$same) {
                continue;
            }
            if (($payload['refusal_reason'] ?? '') === self::UNCONFIRMED) {
                return 'lost';
            }
            $before ??= $past['status'] === 'failed' ? 'failed' : null;
        }

        return $before;
    }

    public function approve(array $operation, string $actor, string $fingerprint, bool $approved, string $reason = '', bool $always = false, ?array $edits = null): array
    {
        if ($operation['kind'] !== 'operation' || !hash_equals($operation['payload']['fingerprint'], $fingerprint)) { throw new MissionException('approval_stale'); }
        if ($operation['status'] !== 'waiting_approval') {
            if (($operation['payload']['approved_by'] ?? null) === $actor && ($operation['payload']['approval_decision'] ?? null) === $approved) { return $operation; }
            throw new MissionException('approval_stale');
        }
        if ($always && !empty($operation['payload']['native_provider'])) { throw new MissionException('native_tool_requires_individual_confirmation', 422); }
        $always = $always && $this->mayLast($operation);
        // Modifier puis accepter (27/09) : seulement ce qu'Avatawork exécute lui-même ; une commande
        // du bac à sable ou une connexion externe s'exécute chez le fournisseur, telle quelle.
        if ($approved && $edits !== null && $edits !== []) {
            if (!empty($operation['payload']['native_provider'])) { throw new MissionException('native_tool_cannot_be_edited', 422); }
            $original = $operation['payload']['arguments'] ?? [];
            $edited = self::editedArguments($original, $edits);
            if ($edited !== $original) {
                $mission = $this->store->get($operation['parent_id']);
                $name = (string) ($operation['payload']['name'] ?? '');
                $this->tools->validate($mission, $name, $edited);
                $operation['payload']['edited_arguments'] = $edited;
                $operation['payload']['context'] = $this->tools->approvalContext($mission, $name, $edited);
                $operation['payload']['edited_by'] = $actor;
            }
        }
        $operation['payload']['approved_by'] = $actor;
        $operation['payload']['approval_decision'] = $approved;
        $operation['payload']['approved_at'] = time();
        $reason = mb_substr(trim($reason), 0, self::MAX_REFUSAL_REASON);
        // Said plainly, with or without a reason: a bare "deny" read to the Agent as a
        // server refusal, and it sent the person off to check permissions (recette 26/09).
        if (!$approved) {
            $operation['payload']['refusal_reason'] = 'La personne a refusé cette action' . ($reason !== '' ? ' et demande à la place : ' . $reason : '.')
                . ' Ne la retente pas.';
        }
        // « Ne plus me demander pour cette action dans cette demande » : la
        // portée est l'outil et la demande, jamais l'espace ni l'assistant.
        if ($approved && $always) {
            $mission = $this->store->get($operation['parent_id']);
            $name = (string) ($operation['payload']['name'] ?? '');
            $granted = $mission['payload']['preauthorized_tools'] ?? [];
            if ($name !== '' && !in_array($name, $granted, true)) {
                $mission['payload']['preauthorized_tools'] = [...$granted, $name];
                $this->store->save($mission, 'mission.tool_preauthorized', ['name' => $name, 'actor_id' => $actor]);
            }
            // « Toujours » vaut aussi pour les mêmes demandes déjà en attente : quatre images
            // demandées d'un coup laissaient trois cartes à cliquer une à une (recette 26/09).
            foreach ($this->store->all('operation', $operation['workspace_id'], $operation['parent_id']) as $sibling) {
                if ($sibling['id'] === $operation['id'] || $sibling['status'] !== 'waiting_approval' || ($sibling['payload']['name'] ?? '') !== $name) { continue; }
                $sibling['payload'] = array_replace($sibling['payload'], ['approved_by' => $actor, 'approval_decision' => true, 'approved_at' => time()]);
                $sibling['status'] = 'approved';
                $this->store->save($sibling);
            }
        }
        $operation['status'] = $approved ? 'approved' : 'rejected';
        return $this->decided($operation);
    }

    /**
     * Whether « Always for this work » may be given to this action: not to what cannot be taken back or is meant to be
     * asked each time, nor to « Act in an application », which covers every action found by search (08/12).
     */
    public function mayLast(array $operation): bool
    {
        $name = (string) ($operation['payload']['name'] ?? '');
        if ($name === MissionTools::WRITE) {
            // The door sends what deletes, shares, moves or publishes through its other tool.
            return true;
        }
        if ($name === AgentConnectors::ACT || !empty($operation['payload']['native_provider'])) {
            return false;
        }
        try {
            $tool = $this->tools->definition($this->store->get($operation['parent_id']), $name);
        } catch (MissionException) {
            return false;
        }

        return ($tool['asks'] ?? false) !== true && (new LastingApproval())->allows((string) ($tool['slug'] ?? $name));
    }

    /** The person decided: a pause ends there, and the Agent goes on now, not at its next round. */
    private function decided(array $operation): array
    {
        [$operation, $mission] = $this->store->gesture(function () use ($operation): array {
            $operation = $this->store->save($operation);
            $mission = $this->store->get($operation['parent_id']);
            if (isset($mission['payload']['pause'])) {
                $mission = $this->store->save(MissionPause::over($mission), 'mission.resume');
            }
            // Nothing waits for the person any more: the work says so at once, not at the next pass of its engine.
            $asked = array_filter(
                iterator_to_array($this->store->all('operation', $mission['workspace_id'], $mission['id']), false),
                static fn (array $other): bool => in_array(
                    $other['status'],
                    ['waiting_approval', 'waiting_answer'],
                    true,
                ),
            );
            if ($asked === [] && in_array($mission['status'], ['waiting_approval', 'waiting_user'], true)) {
                $mission['status'] = $mission['payload']['execution_status'] = 'running';
                $mission = $this->store->save($mission, 'mission.updated');
            }

            return [$operation, $mission];
        });
        $this->launcher?->wake($this->store, $mission, (int) $this->profile->get('poll_seconds', 5));

        return $operation;
    }

    /**
     * La réponse de la personne devient le résultat de l'appel d'outil.
     *
     * Ce n'est pas une approbation : personne n'autorise quoi que ce soit ici,
     * on choisit. Le travail reprend sans nouveau tour manuel.
     *
     * @param list<string> $selected
     * @param list<array{selected?: list<string>, text?: string}> $more the answers to more_questions, in order
     */
    public function answer(array $operation, string $actor, string $fingerprint, array $selected, string $text = '', array $more = []): array
    {
        if ($operation['kind'] !== 'operation' || !hash_equals($operation['payload']['fingerprint'], $fingerprint)) { throw new MissionException('answer_stale'); }
        $arguments = $operation['payload']['arguments'] ?? [];
        [$selected, $text] = $this->validAnswer($arguments, $selected, $text);
        $reply = ['selected' => $selected, 'text' => $text];
        // Les questions posées en même temps reçoivent chacune leur réponse, dans l'ordre.
        foreach (array_values($arguments['more_questions'] ?? []) as $i => $asked) {
            $given = is_array($more[$i] ?? null) ? $more[$i] : [];
            [$picked, $written] = $this->validAnswer($asked, is_array($given['selected'] ?? null) ? $given['selected'] : [], (string) ($given['text'] ?? ''));
            $reply['more'][] = ['question' => (string) $asked['question'], 'selected' => $picked, 'text' => $written];
        }
        $reply = MissionStore::json($reply);
        if ($operation['status'] !== 'waiting_answer') {
            // The same answer received twice is one answer. Another one comes too late: the Agent has gone on.
            $given = $operation['payload']['result']['output'] ?? null;
            if (($operation['payload']['answered_by'] ?? null) === $actor && $given === $reply) {
                return $operation;
            }
            throw new MissionException('answer_stale');
        }
        $operation['payload']['answered_by'] = $actor;
        $operation['payload']['answered_at'] = time();
        $operation['payload']['result'] = ['output' => $reply, 'credits' => 0];
        $operation['status'] = 'done';
        return $this->decided($operation);
    }

    /**
     * The person writes while the Agent waits for them: their words answer its question, or come instead of the click
     * on « Allow », which nothing written replaces. True when something waited: the Agent goes on with that.
     *
     * The words go with the first answer and the message is done: it never leaves by two roads. When they do not fit
     * there, or come with documents, the message follows the answers like any other.
     */
    public function said(array $mission, array $command): bool
    {
        $waiting = [];
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (in_array($operation['status'], ['waiting_answer', 'waiting_approval'], true)) {
                array_unshift($waiting, $operation);
            }
        }
        if ($waiting === [] || !$this->access->responds($mission, $command['owner_id'])) {
            return false;
        }
        usort($waiting, static fn (array $one, array $other): int => self::room($other) <=> self::room($one));
        $text = $command['payload']['text'];
        // An answer carries neither a document nor « plan first », and what the Agent asked through the gateway was
        // answered at once: the message then follows it.
        $isAnswered = static fn (array $operation): bool => str_starts_with($operation['payload']['key'] ?? '', 'mcp:');
        $fits = empty($command['payload']['sources']) && !AuthorizationMode::cutsShort($mission['payload'])
            && mb_strlen($text) <= self::room($waiting[0]) && array_filter($waiting, $isAnswered) === [];
        foreach ($waiting as $place => $operation) {
            $this->answerInWords($operation, $command['owner_id'], match (true) {
                !$fits => 'La personne a répondu par un message, qui te parvient juste après.',
                $place > 0 => 'La personne a répondu par un message : tu le lis dans la réponse à ton autre demande.',
                $operation['status'] === 'waiting_answer' => $text,
                default => 'La personne a écrit : « ' . $text . ' »',
            });
        }
        if ($fits) {
            $command['payload']['follows'] = $this->store->lastLine($mission);
            $command['status'] = 'done';
            $this->store->save($command);
        }

        return true;
    }

    /** How many characters of the person's an answer can carry: the engine cuts a refusal of its own tools short. */
    private static function room(array $operation): int
    {
        return match (true) {
            $operation['status'] === 'waiting_answer' => PHP_INT_MAX,
            empty($operation['payload']['native_provider']) => 100000,
            default => 9000,
        };
    }

    private function answerInWords(array $operation, string $actor, string $words): void
    {
        $operation['payload']['answered_by'] = $actor;
        $operation['payload']['answered_at'] = time();
        if ($operation['status'] === 'waiting_answer') {
            $reply = ['selected' => [], 'text' => $words];
            foreach ($operation['payload']['arguments']['more_questions'] ?? [] as $asked) {
                $reply['more'][] = ['question' => (string) ($asked['question'] ?? ''), 'selected' => [],
                    'text' => 'Voir la réponse à la première question.'];
            }
            $operation['payload']['result'] = ['output' => MissionStore::json($reply), 'credits' => 0];
            $operation['payload']['in_words'] = true;
            $operation['status'] = 'done';
            $this->store->save($operation);
            return;
        }
        // No decision is recorded: the same action may be asked again, unlike one the person refused.
        $operation['payload']['refusal_reason'] = 'Cette action n’a pas été faite. ' . $words . ' Suis ce qu’elle '
            . 'dit. Ces mots ne lancent pas l’action : si elle reste utile, corrige-la s’il le faut et redemande-la.';
        $operation['status'] = 'rejected';
        $this->store->save($operation);
    }

    /** @return array{0: list<string>, 1: string} */
    private function validAnswer(array $asked, array $selected, string $text): array
    {
        $offered = array_values(array_filter($asked['options'] ?? [], 'is_string'));
        $selected = array_values(array_unique(array_filter($selected, static fn ($value) => is_string($value) && in_array($value, $offered, true))));
        $text = mb_substr(trim($text), 0, self::MAX_ANSWER_TEXT);
        if ($selected === [] && $text === '') { throw new MissionException('answer_required', 422); }
        if (count($selected) > 1 && ($asked['multiple'] ?? false) !== true) { throw new MissionException('single_answer_expected', 422); }
        return [$selected, $text];
    }

    /** Une réponse libre reste une phrase, pas un document. */
    public const MAX_ANSWER_TEXT = 2000;

    /** Une consigne de correction, pas un cahier des charges. */
    public const MAX_REFUSAL_REASON = 500;

    /**
     * What the Agent reads of a result: what its action gave, as it is. Wrapped once more, every quote of a JSON
     * answer cost a backslash, paid again at each step that follows.
     */
    public static function told(string $name, array $result): string
    {
        if ($result['status'] !== 'done') {
            return MissionStore::json(array_filter([
                'status' => $result['status'],
                'error' => $result['error'] ?? null,
                'reason' => $result['reason'] ?? null,
            ], static fn (?string $value): bool => $value !== null));
        }
        $output = $result['result']['output'] ?? null;
        $output = is_string($output) && $output !== '' ? $output : MissionStore::json($result['result'] ?? []);
        if (in_array($name, [MissionTools::WRITE, MissionTools::CONFIRM], true)) {
            $output = PortiaAnswer::asSent($output);
        }

        return $output . (isset($result['person_edits']) ? "\n\n" . MissionStore::json($result['person_edits']) : '');
    }

    private function result(array $operation): array
    {
        return ['status' => $operation['status'], 'operation_id' => $operation['id'], 'result' => $operation['payload']['result'],
            'error' => $operation['payload']['error'] ?? null, 'reason' => $operation['payload']['refusal_reason'] ?? null]
            + (isset($operation['payload']['edited_arguments']) ? ['person_edits' => [
                'note' => 'La personne a modifié cette action avant de l’autoriser ; c’est cette version qui a été exécutée. Continue sur cette base, ne relance pas l’ancienne.',
                'executed_arguments' => $operation['payload']['edited_arguments']]] : []);
    }

    /**
     * Ce que la personne a changé, appliqué à la demande de l'Agent : seulement des champs qui
     * existent déjà, chacun dans son type (texte, nombre, oui/non). Une liste (images, prises)
     * ne se modifie pas ici. La version obtenue repasse la validation de l'outil.
     */
    public static function editedArguments(array $original, array $edits): array
    {
        foreach ($edits as $key => $value) {
            if (!array_key_exists($key, $original)) { continue; }
            $was = $original[$key];
            if (is_array($was) && is_array($value) && !array_is_list($was)) { $original[$key] = self::editedArguments($was, $value); continue; }
            if (is_string($was) && is_string($value)) { $original[$key] = mb_substr($value, 0, 5000); }
            elseif ((is_int($was) || is_float($was)) && is_numeric($value)) { $original[$key] = is_int($was) ? (int) $value : (float) $value; }
            elseif (is_bool($was) && is_bool($value)) { $original[$key] = $value; }
        }
        return $original;
    }
}
