<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ConnectionGrants
{
    public function __construct(private MissionStore $store, private EntityManagerInterface $em, private MissionMembership $membership,
        private ?\Composio\Domain\Repositories\ComposioConnectionRepositoryInterface $repository = null,
        private ?MicrosoftDelegations $microsoft = null,
        private ?\AgentWork\Infrastructure\RuntimeProfile $profile = null,
        private ?\Composio\Infrastructure\Http\ComposioCatalog $catalog = null,
        private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }

    public function grant(WorkspaceEntity $workspace, UserEntity $owner, array $input, string $key): array
    {
        if (($input['provider'] ?? '') === 'microsoft') {
            if (!$this->microsoft) { throw new MissionException('microsoft_not_configured'); }
            return $this->microsoft->grant($workspace, $owner, $input, $key);
        }
        $this->membership->assert($workspace, $owner);
        $connection = $this->connection((string) ($input['connection_id'] ?? ''), $workspace);
        if (!$connection->getUser()->getId()->equals($owner->getId())) { throw new MissionException('connection_owner_required', 403); }
        $enterprise = ($input['enterprise'] ?? false) === true;
        if ($enterprise && !$workspace->getOwner()->getId()->equals($owner->getId())) { throw new MissionException('workspace_owner_required', 403); }
        foreach (['user_ids', 'actions'] as $list) {
            if (!is_array($input[$list] ?? []) || array_filter($input[$list] ?? [], fn ($v) => !is_string($v))) { throw new MissionException('invalid_delegation', 422); }
        }
        $users = array_values(array_unique($input['user_ids'] ?? []));
        $actions = array_values(array_unique($input['actions'] ?? []));
        $model = (string) ($input['model'] ?? '');
        $expires = (int) ($input['expires_at'] ?? 0);
        if ($users === [] && !$enterprise || $actions === [] || $expires <= time()) { throw new MissionException('scoped_delegation_required', 422); }
        if (array_diff($actions, $this->compatibleActions($connection))) { throw new MissionException('connection_action_unavailable', 422); }
        $profile = $this->profile?->model($model) ?? throw new MissionException('model_not_qualified', 422);
        $actionSlugs = [];
        foreach ($actions as $name) {
            $tool = $profile['tools'][$name] ?? [];
            if (($tool['handler'] ?? '') !== 'composio' || empty($tool['slug'])) { throw new MissionException('connection_action_unavailable', 422); }
            $actionSlugs[$name] = $tool['slug'];
        }
        foreach ($users as $id) {
            $user = $this->em->find(UserEntity::class, new Id($id));
            if (!$user) { throw new MissionException('delegate_not_found', 422); }
            $this->membership->assert($workspace, $user);
        }
        $payload = ['connection_id' => (string) $connection->getId(), 'user_ids' => $users, 'actions' => $actions, 'model' => $model, 'action_slugs' => $actionSlugs, 'expires_at' => $expires, 'enterprise' => $enterprise];
        $grant = $this->store->create('delegation', (string) $workspace->getId(), (string) $owner->getId(), (string) $owner->getId() . ':' . $key, $payload, null, 'active');
        if (MissionStore::fingerprint($grant['payload']) !== MissionStore::fingerprint($payload)) { throw new MissionException('idempotency_payload_mismatch'); }
        return $grant;
    }
    /**
     * Cette délégation couvre-t-elle cette action, pour cette capacité ?
     *
     * La règle est la même quand on enregistre le mode agent d'un assistant et
     * quand la mission s'exécute. Elle est écrite ici et appelée des deux
     * côtés : une association acceptée à la configuration puis refusée en
     * production est un piège tendu à celui qui l'a enregistrée.
     *
     * @param array<string,mixed> $delegation charge utile de la délégation
     */
    public static function delegationCovers(array $delegation, string $tool, string $model, ?string $slug): bool
    {
        return ($delegation['model'] ?? '') === $model
            && !empty($delegation['action_slugs'][$tool])
            && $delegation['action_slugs'][$tool] === $slug
            && in_array($tool, $delegation['actions'] ?? [], true);
    }

    /** Refuse maintenant une association que l'exécution refuserait plus tard. */
    public function assertDelegationCovers(string $delegationId, string $tool, string $model, ?string $slug, WorkspaceEntity $workspace): void
    {
        $grant = $this->store->get($delegationId, (string) $workspace->getId());
        if ($grant['kind'] !== 'delegation' || !self::delegationCovers($grant['payload'], $tool, $model, $slug)) {
            throw new MissionException('agent_connection_action_unavailable', 422);
        }
    }

    public function resolve(array $mission, string $tool, WorkspaceEntity $workspace): ComposioConnectionEntity
    {
        $binding = $mission['payload']['configuration']['connections'][$tool] ?? [];
        $connection = $this->connection((string) ($binding['connection_id'] ?? ''), $workspace);
        $this->membership->assert($workspace, $connection->getUser());
        $users = array_unique([$mission['owner_id'], ...($mission['payload']['collaborators'] ?? [])]);
        foreach ($users as $userId) {
            if ($userId === (string) $connection->getUser()->getId()) { continue; }
            $grant = $this->store->get((string) ($binding['delegation_id'] ?? ''), $mission['workspace_id']);
            $g = $grant['payload'];
            if (!self::delegationCovers($g, $tool, (string) ($mission['payload']['configuration']['model'] ?? ''),
                $mission['payload']['configuration']['profile']['tools'][$tool]['slug'] ?? null)) {
                throw new MissionException('connection_delegation_review_required', 403);
            }
            if ($grant['kind'] !== 'delegation' || $grant['status'] !== 'active' || $grant['owner_id'] !== (string) $connection->getUser()->getId()
                || ($g['connection_id'] ?? null) !== (string) $connection->getId() || ($g['expires_at'] ?? 0) <= time()
                || (!(($g['enterprise'] ?? false) === true) && !in_array($userId, $g['user_ids'] ?? [], true))) { throw new MissionException('connection_delegation_required', 403); }
        }
        return $connection;
    }
    private function connection(string $id, WorkspaceEntity $workspace): ComposioConnectionEntity
    {
        try { $c = $this->em->find(ComposioConnectionEntity::class, new Id($id)); }
        catch (\Throwable) { throw new MissionException('connection_unavailable', 403); }
        if (!$c) { throw new MissionException('connection_unavailable', 403); }
        $this->em->refresh($c);
        if (!$c->isUsable() || !$c->getWorkspace()->getId()->equals($workspace->getId())) { throw new MissionException('connection_unavailable', 403); }
        return $c;
    }
    public function visible(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->membership->assert($workspace, $user); $result = [];
        foreach ($this->repository?->listForUser($workspace->getId(), $user->getId()) ?? [] as $connection) {
            if ($connection->isUsable()) {
                $identity = $connection->getUser()->getEmail()?->value ?? (string) $connection->getUser()->getId();
                $result[] = ['id' => (string) $connection->getId(), 'label' => $connection->getToolkit() . ' · ' . $identity,
                    'delegation_id' => null, 'actions' => null, 'account_owner_id' => (string) $connection->getUser()->getId(),
                    'account_identity' => $identity, 'account_scope' => 'personal'];
            }
        }
        foreach ($this->store->list('delegation', (string) $workspace->getId(), null, 500) as $grant) {
            $p = $grant['payload'];
            if ($grant['status'] !== 'active' || $p['expires_at'] <= time()
                || (!$p['enterprise'] && !in_array((string) $user->getId(), $p['user_ids'], true))) { continue; }
            try { $connection = $this->connection($p['connection_id'], $workspace); $this->membership->assert($workspace, $connection->getUser()); }
            catch (MissionException) { continue; }
            if (empty($p['action_slugs']) || empty($p['model'])) { continue; }
            $identity = $connection->getUser()->getEmail()?->value ?? (string) $connection->getUser()->getId();
            $result[] = ['id' => (string) $connection->getId(), 'label' => $this->text(':toolkit · :identity (delegated)', $user, [':toolkit' => $connection->getToolkit(), ':identity' => $identity]),
                'delegation_id' => $grant['id'], 'actions' => $p['actions'], 'model' => $p['model'],
                'account_owner_id' => (string) $connection->getUser()->getId(), 'account_identity' => $identity,
                'account_scope' => ($p['enterprise'] ?? false) ? 'enterprise' : 'delegated'];
        }
        foreach ($result as &$entry) {
            $entry['provider'] = 'composio';
            try { $compatible = $this->compatibleActions($this->connection($entry['id'], $workspace)); }
            catch (\Throwable) { $compatible = []; $entry['unavailable_reason'] = 'connection_catalogue_unavailable'; }
            $entry['actions'] = $entry['actions'] === null ? $compatible : array_values(array_intersect($entry['actions'], $compatible));
        }
        unset($entry);
        return [...$result, ...($this->microsoft?->visible($workspace, $user) ?? [])];
    }
    private function compatibleActions(ComposioConnectionEntity $connection): array
    {
        if (!$this->profile || !$this->catalog) { return []; }
        $slugs = array_column($this->catalog->actions($connection->getToolkit()), 'slug'); $result = [];
        foreach ($this->profile->catalogue() as $model) {
            foreach ($this->profile->model($model)['tools'] ?? [] as $name => $tool) {
                if (($tool['handler'] ?? '') === 'composio' && in_array($tool['slug'] ?? '', $slugs, true)) { $result[] = $name; }
            }
        }
        return array_values(array_unique($result));
    }
}
