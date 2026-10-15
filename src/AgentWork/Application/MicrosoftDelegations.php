<?php
declare(strict_types=1);
namespace AgentWork\Application;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\DelegatedWriteContextFactory;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
/** Explicit delegation of one linked identity within one SharePoint binding. */
final class MicrosoftDelegations
{
    public function __construct(private MissionStore $store, private EntityManagerInterface $em, private MissionMembership $members,
        private DelegatedWriteContextFactory $contexts, private AccessDecisionService $access, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }
    public function grant(WorkspaceEntity $workspace, UserEntity $owner, array $input, string $key): array
    {
        $this->members->assert($workspace, $owner);
        $binding = $this->em->find(SharePointBindingEntity::class, new Id((string) ($input['binding_id'] ?? '')));
        if (!$binding || !$binding->getWorkspace()->getId()->equals($workspace->getId()) || !$this->access->isGranted(AccessCapability::READ, $owner, $binding->getWorkFolder())) { throw new MissionException('binding_not_found', 404); }
        $this->contexts->create($workspace->getId(), $binding, $owner);
        $users = $input['user_ids'] ?? []; $actions = $input['actions'] ?? []; $enterprise = ($input['enterprise'] ?? false) === true;
        if (!is_array($users) || !is_array($actions) || $actions === [] || array_diff($actions, ['read', 'sharepoint_folder', 'sharepoint_upload'])
            || (!$enterprise && $users === []) || (int) ($input['expires_at'] ?? 0) <= time()) { throw new MissionException('scoped_delegation_required', 422); }
        if ($enterprise && !$workspace->getOwner()->getId()->equals($owner->getId())) { throw new MissionException('workspace_owner_required', 403); }
        foreach ($users as $id) { $u = $this->em->find(UserEntity::class, new Id($id)); if (!$u) { throw new MissionException('delegate_not_found', 422); } $this->members->assert($workspace, $u); }
        $payload = ['binding_id' => (string) $binding->getId(), 'user_ids' => array_values(array_unique($users)), 'actions' => array_values(array_unique($actions)), 'enterprise' => $enterprise, 'expires_at' => (int) $input['expires_at']];
        $grant = $this->store->create('microsoft_delegation', (string) $workspace->getId(), (string) $owner->getId(), (string) $owner->getId() . ':' . $key, $payload, status: 'active');
        if (MissionStore::fingerprint($grant['payload']) !== MissionStore::fingerprint($payload)) { throw new MissionException('idempotency_payload_mismatch'); }
        return $grant;
    }
    public function actor(array $source, WorkspaceEntity $workspace, UserEntity $requester, ?string $action = null): UserEntity
    {
        $this->members->assert($workspace, $requester);
        $action ??= 'read';
        if (empty($source['delegation_id'])) { return $requester; }
        $grant = $this->store->get((string) $source['delegation_id'], (string) $workspace->getId());
        $p = $grant['payload'];
        if ($grant['kind'] !== 'microsoft_delegation' || $grant['status'] !== 'active' || ($p['binding_id'] ?? '') !== ($source['id'] ?? '')
            || ($p['expires_at'] ?? 0) <= time() || ($action !== null && !in_array($action, $p['actions'] ?? [], true))
            || (!(($p['enterprise'] ?? false) === true) && $grant['owner_id'] !== (string) $requester->getId() && !in_array((string) $requester->getId(), $p['user_ids'] ?? [], true))) { throw new MissionException('microsoft_delegation_revoked', 403); }
        $actor = $this->em->find(UserEntity::class, new Id($grant['owner_id']));
        if (!$actor) { throw new MissionException('microsoft_delegation_revoked', 403); }
        $this->em->refresh($actor); $this->members->assert($workspace, $actor); return $actor;
    }
    public function visible(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->members->assert($workspace, $user); $this->access->invalidateCache(); $result = [];
        foreach ($this->em->getRepository(SharePointBindingEntity::class)->findBy(['workspace' => $workspace]) as $binding) {
            if ($binding->getState() !== \Microsoft\Domain\ValueObjects\SharePointResourceState::ACTIVE
                || !$binding->getSite()->isActive() || !$binding->getSite()->getConnection()->isActive()
                || !$this->access->isGranted(AccessCapability::READ, $user, $binding->getWorkFolder())) { continue; }
            try { $this->contexts->create($workspace->getId(), $binding, $user); } catch (\DomainException) { continue; }
            $identity = $user->getEmail()?->value ?? (string) $user->getId();
            $result[] = ['id' => (string) $binding->getId(), 'binding_id' => (string) $binding->getId(), 'provider' => 'microsoft',
                'label' => 'Microsoft · ' . $identity . ' · ' . $binding->getDisplayPath(), 'delegation_id' => null,
                'account_owner_id' => (string) $user->getId(), 'account_identity' => $identity, 'account_scope' => 'personal',
                'actions' => ['read', 'sharepoint_folder', 'sharepoint_upload']];
        }
        foreach ($this->store->list('microsoft_delegation', (string) $workspace->getId(), null, 500) as $grant) {
            $p = $grant['payload'];
            if ($grant['status'] !== 'active' || ($p['expires_at'] ?? 0) <= time()
                || (!(($p['enterprise'] ?? false) === true) && !in_array((string) $user->getId(), $p['user_ids'] ?? [], true))) { continue; }
            try {
                $binding = $this->em->find(SharePointBindingEntity::class, new Id((string) ($p['binding_id'] ?? '')));
                $owner = $this->em->find(UserEntity::class, new Id($grant['owner_id']));
                if (!$binding || !$owner || !$binding->getWorkspace()->getId()->equals($workspace->getId())
                    || !$this->access->isGranted(AccessCapability::READ, $user, $binding->getWorkFolder())) { continue; }
                $this->members->assert($workspace, $owner); $this->contexts->create($workspace->getId(), $binding, $owner);
            } catch (\Throwable) { continue; }
            $identity = $owner->getEmail()?->value ?? (string) $owner->getId();
            $result[] = ['id' => (string) $binding->getId(), 'binding_id' => (string) $binding->getId(), 'provider' => 'microsoft',
                'label' => $this->text('Microsoft · :identity (delegated) · :path', $user, [':identity' => $identity, ':path' => $binding->getDisplayPath()]), 'delegation_id' => $grant['id'],
                'account_owner_id' => (string) $owner->getId(), 'account_identity' => $identity,
                'account_scope' => ($p['enterprise'] ?? false) ? 'enterprise' : 'delegated', 'actions' => $p['actions'] ?? []];
        }
        return $result;
    }
}
