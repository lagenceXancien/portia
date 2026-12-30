<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Chat\AutomationThread;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Le banc d'essai de l'admin : essayer un Agent avant de le rendre
 * automatisable, sur le vrai moteur, dans l'espace de l'admin et à ses frais.
 *
 * - Ponctuel : une demande comme dans le chat, avec questions et accords, bornée à trois fois l'estimation.
 * - Long : la même, dont le budget s'étend tant que le solde le permet.
 * - Automatisé : exactement une exécution de routine, sans témoin ni question, bornée comme une routine.
 *
 * Chaque essai ouvre sa conversation, où l'admin lit le travail ; la fiche en
 * garde l'historique, avec l'état réel et le coût.
 */
final class AgentTests
{
    public const MODES = ['ponctuel', 'long', 'automatise'];
    private const KIND = 'agent_test';
    private const SCOPE = 'platform';

    public function __construct(private MissionStore $store, private MissionService $missions, private AgentDefinitions $agents, private ?AutomationThread $thread = null) {}

    /** Ce que l'essai coûterait au plus, affiché avant de le lancer. */
    public function estimate(UserEntity $user, string $agentId, string $prompt, string $mode, WorkspaceEntity $workspace): array
    {
        self::admin($user);
        $definition = $this->agents->resolveForMission($agentId, $workspace);
        $estimate = (float) ceil(MissionPreparations::estimate($definition, $prompt, $this->store));
        $cap = $this->cap($definition, $estimate, $mode, $workspace);

        return ['estimate' => $estimate, 'cap' => $cap, 'available' => MissionBilling::available($workspace)];
    }

    public function launch(UserEntity $user, WorkspaceEntity $workspace, string $agentId, string $prompt, string $mode, string $key): array
    {
        self::admin($user);
        $prompt = trim($prompt);
        if ($prompt === '' || mb_strlen($prompt) > 20000) { throw new MissionException('task_required', 422); }
        if (!in_array($mode, self::MODES, true)) { throw new MissionException('invalid_agent_test_mode', 422); }
        $definition = $this->agents->resolveForMission($agentId, $workspace);
        $estimate = (float) ceil(MissionPreparations::estimate($definition, $prompt, $this->store));
        $cap = $this->cap($definition, $estimate, $mode, $workspace);

        // Tous les connecteurs que l'admin permet à l'Agent, par ses propres connexions :
        // l'essai voit ce qu'une routine qui les choisit tous verrait (24/09).
        $input = ['agent_id' => $agentId, 'prompt' => $prompt, 'connectors' => $definition['definition']['connectors'] ?? []]
            + ($cap !== null ? ['credit_cap' => $cap, 'accept_credit_cap' => true] : []);
        // Comme une routine, chaque essai finit par « Résumé : », qui dit aussi « Non fait » :
        // l'historique du banc montre ce que l'Agent a réussi, pas seulement qu'il s'est arrêté.
        $input['prompt'] .= MissionTriggers::SUMMARY_REQUEST;
        $mission = $this->missions->create($workspace, $user, $input, 'agent-test:' . $agentId . ':' . $key, $mode === 'automatise' ? 'agent_test' : 'manual');

        // The history row comes first: the work is accepted and will be charged,
        // whatever happens to its conversation.
        $this->store->create(self::KIND, self::SCOPE, (string) $user->getId(), 'agent-test:' . $mission['id'],
            ['agent_id' => $agentId, 'mode' => $mode, 'prompt' => $prompt,
                // The same request on another version tells what a change of the Agent brought (25/12).
                'version' => $definition['revision'],
                'mission_id' => $mission['id'], 'workspace_id' => (string) $workspace->getId()], $agentId, 'done');

        $conversation = null;
        if ($this->thread) {
            // The bare Agent id: it becomes a parent_id, a column of 36 characters.
            $trigger = ['id' => $agentId, 'workspace_id' => (string) $workspace->getId(),
                'owner_id' => (string) $user->getId(),
                'payload' => ['label' => 'Essai · ' . $definition['definition']['name'], 'timezone' => 'UTC', 'mission' => ['prompt' => $prompt]]];
            try {
                $conversation = $this->thread->open($trigger, $workspace, $user, 'agent-test:' . $mission['id']);
                $mission = $this->store->get($mission['id']);
                $mission['payload']['conversation_id'] = $conversation;
                $mission = $this->store->save($mission);
                $this->thread->announce($trigger, $mission);
            } catch (\Throwable $error) {
                error_log('agent test conversation: ' . $error->getMessage());
            }
        }

        return ['mission_id' => $mission['id'], 'conversation_id' => $conversation, 'cap' => $cap];
    }

    /** L'historique des essais d'un Agent, du plus récent au plus ancien. */
    public function history(UserEntity $user, string $agentId): array
    {
        self::admin($user, AdminPermission::AGENTS_VIEW);
        $tests = [];
        foreach ($this->store->all(self::KIND, self::SCOPE, $agentId) as $row) {
            $p = $row['payload'];
            try { $mission = $this->store->get($p['mission_id']); }
            catch (MissionException) { continue; }
            $tests[] = ['id' => $row['id'], 'mode' => $p['mode'], 'prompt' => $p['prompt'], 'created_at' => $row['created_at'],
                'status' => $mission['payload']['execution_status'] ?? $mission['status'], ...MissionTriggers::result($this->store, $mission),
                'charged_credits' => isset($mission['payload']['charged_credits']) ? (float) $mission['payload']['charged_credits'] : null,
                'version' => $p['version'] ?? null,
                'seconds' => isset($mission['payload']['finished_at'])
                    ? max(0, (int) $mission['payload']['finished_at'] - (int) $mission['created_at']) : null,
                'conversation_id' => $mission['payload']['conversation_id'] ?? $p['conversation_id'] ?? null];
            if (count($tests) >= 20) { break; }
        }
        return $tests;
    }

    /**
     * Ponctuel et Automatisé : trois fois l'estimation, dans le solde de l'espace (et le maximum de l'admin
     * pour Automatisé) ; Long : sans plafond fixe.
     */
    private function cap(array $definition, float $estimate, string $mode, WorkspaceEntity $workspace): ?float
    {
        if ($mode === 'long') { return null; }
        $cap = max(1.0, min(3 * $estimate, MissionBilling::available($workspace) ?? PHP_FLOAT_MAX));
        $max = AgentDefinitions::automation($definition['definition'])['max_credits'];
        return $mode === 'automatise' && $max !== null ? min($cap, $max) : $cap;
    }

    /** Reading needs admin.agents.view, running a test needs admin.agents.manage (admin roles, lot 4). */
    private static function admin(UserEntity $user, AdminPermission $right = AdminPermission::AGENTS_MANAGE): void
    {
        if (!$user->canAdmin($right)) { throw new MissionException('platform_administrator_required', 403); }
    }
}
