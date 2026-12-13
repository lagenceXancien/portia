<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Assistant\Domain\ValueObjects\Status;
use Ai\Domain\ValueObjects\Visibility;
use Access\Domain\ValueObjects\AccessPolicyMode;
use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Assistant\Domain\Entities\AssistantEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final class MissionAccess
{
    public function __construct(private EntityManagerInterface $em, private AccessDecisionService $access, private MissionMembership $membership, private ConnectionGrants $connections,
        private ?\Rag\Application\Security\SharePointEffectiveAccessService $ragAccess = null,
        private ?\Microsoft\Application\Graph\DelegatedWriteContextFactory $microsoftContexts = null,
        private ?\Microsoft\Application\SharePoint\SharePointBrowserInterface $microsoftBrowser = null,
        private ?MicrosoftDelegations $microsoftDelegations = null) {}

    /**
     * Les dossiers que cette personne peut donner à une routine, selon la règle
     * même que `sources()` applique à l'enregistrement. La liste générale des
     * dossiers ne filtre qu'en mode appliqué : un membre se voyait proposer des
     * dossiers qu'on lui refusait ensuite (24/09).
     *
     * @return list<array{id:string,name:string}>
     */
    public function usableFolders(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $folders = $this->em->createQuery('SELECT f FROM ' . WorkFolderEntity::class . ' f WHERE f.workspace = :workspace AND f.deletedAt IS NULL AND f.status = :active ORDER BY f.name ASC')
            // Comme WorkFolderRepository : l'identifiant binaire, pas l'entité (sinon aucune ligne).
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), \Doctrine\DBAL\Types\Types::STRING)
            ->setParameter('active', \WorkFolder\Domain\ValueObjects\WorkFolderStatus::ACTIVE->value)->getResult();
        return array_values(array_map(static fn (WorkFolderEntity $f) => ['id' => (string) $f->getId(), 'name' => $f->getName(), 'path' => self::path($f)],
            array_filter($folders, fn (WorkFolderEntity $f) => $this->access->isGranted(AccessCapability::READ, $user, $f))));
    }

    /** « Client / Campagne / Brief »: seven folders named « Brief » are told apart by where they sit (13/12). */
    private static function path(WorkFolderEntity $folder): string
    {
        $names = [];
        for ($f = $folder, $depth = 0; $f !== null && $depth < 50; $f = $f->getParent(), $depth++) {
            array_unshift($names, $f->getName());
        }

        return implode(' / ', $names);
    }

    public function identities(array $mission, bool $requireMembership = true): array
    {
        // Workers must never reuse a previous activity's identity map or access cache.
        $workspace = $this->em->find(WorkspaceEntity::class, new Id($mission['workspace_id']));
        $user = $this->em->find(UserEntity::class, new Id($mission['owner_id']));
        if (!$workspace || !$user) { throw new MissionException('mission_identity_unavailable', 403); }
        \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->em, $workspace);
        \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->em, $user);
        if ($requireMembership) { $this->member($workspace, $user); }
        return [$workspace, $user];
    }
    /** Accounting cleanup must not recreate a deleted initiator. */
    public function billingWorkspace(array $mission): WorkspaceEntity
    {
        $workspace = $this->em->find(WorkspaceEntity::class, new Id($mission['workspace_id']));
        if (!$workspace) { throw new MissionException('mission_workspace_unavailable', 409); }
        // Keep the managed identity shared by Billing associations. Corrections
        // reread the persisted balance under lock before replacing its value object.
        return $workspace;
    }

    public function member(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $this->membership->assert($workspace, $user);
    }

    /**
     * Cette personne peut-elle se servir de cet assistant ?
     *
     * C'est la question qui décide qui peut lancer sa configuration agentique.
     * La réponse doit être exactement celle que le produit donne déjà quand il
     * affiche l'assistant : aujourd'hui la visibilité, et l'octroi explicite
     * lorsque la politique d'accès est appliquée. Une règle plus généreuse
     * ouvrirait des consignes que leur auteur n'a partagées avec personne.
     */
    public function canUseAssistant(?string $assistantId, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        if ($assistantId === null || $assistantId === '') { return false; }
        try { $assistant = $this->em->find(AssistantEntity::class, new Id($assistantId)); }
        catch (\Throwable) { return false; }
        if (!$assistant instanceof AssistantEntity || $assistant->getStatus() !== Status::ACTIVE) { return false; }
        if ($this->access->isGranted(AccessCapability::USE, $user, $assistant)) { return true; }

        return AccessPolicyMode::current() !== AccessPolicyMode::ENFORCE
            && $this->visible($assistant, $workspace, $user);
    }

    /** La règle de visibilité des assistants, telle que le produit l'applique. */
    private function visible(AssistantEntity $assistant, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        $visibility = $assistant->getVisibility();
        if ($visibility === Visibility::PUBLIC) { return true; }

        $owning = $assistant->getWorkspace();
        if (!$owning || !$owning->getId()->equals($workspace->getId())) { return false; }

        return $visibility === Visibility::WORKSPACE
            ? $owning->hasUser($user)
            : $assistant->getUser()?->getId()->equals($user->getId()) === true;
    }

    /** Ce document fait-il partie de la base d'un assistant que cette personne peut utiliser ? */
    private function belongsToUsableAssistant(
        object $unit,
        mixed $assistantId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): bool {
        if (!is_string($assistantId) || !$this->canUseAssistant($assistantId, $workspace, $user)) { return false; }

        try { $assistant = $this->em->find(AssistantEntity::class, new Id($assistantId)); }
        catch (\Throwable) { return false; }
        if (!$assistant instanceof AssistantEntity) { return false; }

        foreach ($assistant->getDataset() as $candidate) {
            if ((string) $candidate->getId() === (string) $unit->getId()) { return true; }
        }

        return false;
    }

    public function assert(array $mission, WorkspaceEntity $workspace, UserEntity $user, bool $ownerOnly = false, bool $checkSources = true): void
    {
        if ($mission['kind'] !== 'mission' || $mission['workspace_id'] !== (string) $workspace->getId()) { throw new MissionException('mission_not_found', 404); }
        $this->member($workspace, $user);
        $isOwner = $mission['owner_id'] === (string) $user->getId();
        // A.1.4 (22/11): whoever may edit the work's project reads its card too, to answer it.
        if (!$isOwner && ($ownerOnly || (!in_array((string) $user->getId(), $mission['payload']['collaborators'] ?? [], true) && !$this->projectEditor($mission, $user)))) { throw new MissionException('mission_not_found', 404); }
        $owner = $this->em->find(UserEntity::class, new Id($mission['owner_id']));
        if (!$owner || !$this->access->isGranted(AccessCapability::READ, $user, new \AgentWork\Domain\MissionResource(new Id($mission['id']), $workspace, $owner))) { throw new MissionException('mission_not_found', 404); }
        if ($checkSources) {
            $this->sources($mission['payload']['sources'] ?? [], $workspace, $user);
            $this->connections($mission, $workspace);
        }
    }

    /**
     * Whether this person may edit the project the work was started in (A.1.4, 22/11): the team answers
     * an Agent's question or approval, not only the person who launched it.
     */
    public function projectEditor(array $mission, UserEntity $user): bool
    {
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') !== 'work_folder') { continue; }
            try { $folder = $this->em->find(WorkFolderEntity::class, new Id((string) ($source['id'] ?? ''))); }
            catch (\Throwable) { continue; }
            if ($folder && $this->access->isGranted(AccessCapability::EDIT, $user, $folder)) { return true; }
        }
        return false;
    }

    /** The first name of the person who launched the work, for the card's « whose turn ». */
    public function ownerName(array $mission): ?string
    {
        $owner = $this->em->find(UserEntity::class, new Id($mission['owner_id']));
        return $owner ? (trim((string) $owner->getFirstName()->value) ?: null) : null;
    }

    /** Who may answer the work's questions and approvals: its owner, or (A.1.4) an editor of its project. */
    public function assertResponder(array $mission, WorkspaceEntity $workspace, UserEntity $user): void
    {
        if ($mission['owner_id'] === (string) $user->getId()) { $this->assert($mission, $workspace, $user, true); return; }
        if ($mission['kind'] !== 'mission' || $mission['workspace_id'] !== (string) $workspace->getId()) { throw new MissionException('mission_not_found', 404); }
        $this->member($workspace, $user);
        if (!$this->projectEditor($mission, $user)) { throw new MissionException('mission_not_found', 404); }
    }

    /**
     * Whether this person may change the work, not only read it (t24, 01/10): retouch its edit, spend the
     * workspace's credits on it. Its owner may; someone it is shared with, as an editor -- like any shared resource.
     * Call after assert().
     */
    public function canWrite(array $mission, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        if ($mission['owner_id'] === (string) $user->getId()) { return true; }
        $owner = $this->em->find(UserEntity::class, new Id($mission['owner_id']));

        return $owner !== null && $this->access->isGranted(AccessCapability::EDIT, $user, new \AgentWork\Domain\MissionResource(new Id($mission['id']), $workspace, $owner));
    }

    public function sources(array $sources, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->invalidateCache();
        $resolved = [];
        foreach ($sources as $source) {
            if (!is_array($source)) { throw new MissionException('unsupported_source', 422); }
            $class = match ($source['type'] ?? '') {
                'library_item' => AbstractLibraryItemEntity::class,
                'work_folder' => WorkFolderEntity::class,
                'assistant' => AssistantEntity::class,
                'preset' => \Preset\Domain\Entities\PresetEntity::class,
                'rag_document' => \Rag\Domain\Entities\RagRemoteDocumentEntity::class,
                'data_unit' => \Dataset\Domain\Entities\AbstractDataUnitEntity::class,
                'sharepoint_binding' => \Microsoft\Domain\Entities\SharePointBindingEntity::class,
                default => throw new MissionException('unsupported_source', 422),
            };
            try { $entity = $this->em->find($class, new Id($source['id'] ?? '')); }
            catch (\Throwable) { throw new MissionException('source_unavailable', 403); }
            if (!$entity) { throw new MissionException('source_unavailable', 403); }
            \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->em, $entity);
            $ws = $entity->getWorkspace();
            if ($entity instanceof \Microsoft\Domain\Entities\SharePointBindingEntity) {
                if (!$ws->getId()->equals($workspace->getId()) || !$this->access->isGranted(AccessCapability::READ, $user, $entity->getWorkFolder())
                    || $entity->getState() !== \Microsoft\Domain\ValueObjects\SharePointResourceState::ACTIVE || !$entity->getSite()->isActive()
                    || !$this->microsoftContexts || !$this->microsoftBrowser) { throw new MissionException('sharepoint_source_access_revoked', 403); }
                $actor = $this->microsoftDelegations?->actor($source, $workspace, $user) ?? $user;
                try { $this->microsoftBrowser->itemWithinRoot($this->microsoftContexts->create($workspace->getId(), $entity, $actor), $entity->getDrive(), $entity->getFolderItemId(), $entity->getFolderItemId()); }
                catch (\Throwable) { throw new MissionException('sharepoint_source_access_revoked', 403); }
                $resolved[] = $entity; continue;
            }
            if ($entity instanceof \Rag\Domain\Entities\RagRemoteDocumentEntity) {
                if (!$ws->getId()->equals($workspace->getId())
                    || in_array($entity->getClassification(), [\Rag\Domain\ValueObjects\RagClassification::CONFIDENTIAL, \Rag\Domain\ValueObjects\RagClassification::CRITICAL], true)
                    || $entity->getStatus() !== \Rag\Domain\ValueObjects\RagDocumentStatus::READY
                    || $entity->getAclVersion() !== $workspace->getAuthzVersion()
                    || $entity->getProvenance()->getState() !== \Microsoft\Domain\ValueObjects\SharePointProvenanceState::CURRENT
                    || $entity->getBinding()->getState() !== \Microsoft\Domain\ValueObjects\SharePointResourceState::ACTIVE
                    || $entity->getBinding()->getDrive()->getState() !== \Microsoft\Domain\ValueObjects\SharePointResourceState::ACTIVE
                    || !$entity->getBinding()->getSite()->isActive()
                    || !$entity->getBinding()->getSite()->getConnection()->isActive()
                    || !$this->ragAccess) { throw new MissionException('rag_source_access_revoked', 403); }
                $allowed = $this->ragAccess->needsRefresh($user, $workspace, $entity)
                    ? $this->ragAccess->verify($user, $workspace, $entity)
                    : $this->ragAccess->hasCurrentAllow($user, $workspace, $entity);
                if (!$allowed) { throw new MissionException('rag_source_access_revoked', 403); }
                $resolved[] = $entity; continue;
            }
            // La base de connaissances d'un assistant appartient à son auteur.
            // Un collègue à qui l'assistant est ouvert ne possède aucun droit
            // sur ces documents, et n'en verra jamais le contenu : c'est
            // l'assistant qui les lit pour lui. C'est donc le droit d'utiliser
            // cet assistant qui répond, et l'appartenance est revérifiée ici
            // pour qu'on ne puisse pas nommer n'importe quel document.
            $vouched = $entity instanceof \Dataset\Domain\Entities\AbstractDataUnitEntity
                && $this->belongsToUsableAssistant($entity, $source['assistant'] ?? null, $workspace, $user);

            if (($ws !== null && !$ws->getId()->equals($workspace->getId()))
                || (!$vouched && !$this->access->isGranted(AccessCapability::READ, $user, $entity))) { throw new MissionException('source_access_revoked', 403); }
            $resolved[] = $entity;
        }
        return $resolved;
    }

    /**
     * What an id stands for, said by its name (a person, a folder, a document), for the approval card; null when it
     * names nothing of Portia (15/11 bench: cards showed « assignee id 019f… »).
     */
    public function nameOf(string $id): ?string
    {
        try { $key = new Id($id); } catch (\Throwable) { return null; }
        $user = $this->em->find(UserEntity::class, $key);
        if ($user instanceof UserEntity) { return trim($user->getFirstName()->value . ' ' . $user->getLastName()->value); }
        $folder = $this->em->find(WorkFolderEntity::class, $key);
        if ($folder instanceof WorkFolderEntity) { return $folder->getName(); }
        $item = $this->em->find(AbstractLibraryItemEntity::class, $key);
        return $item instanceof AbstractLibraryItemEntity ? (string) $item->getTitle()->value : null;
    }

    /** A member of a shared work, to replay what the Agent reads as them too (la porte Portia, 15/11). */
    public function user(string $id): ?UserEntity
    {
        return $this->em->find(UserEntity::class, new Id($id));
    }

    public function audience(array $mission): void
    {
        [$workspace, $owner] = $this->identities($mission);
        $this->connections($mission, $workspace);
        $this->sources($mission['payload']['sources'], $workspace, $owner);
        foreach ($mission['payload']['collaborators'] ?? [] as $id) {
            $user = $this->em->find(UserEntity::class, new Id($id));
            if (!$user) { throw new MissionException('collaborator_unavailable', 403); }
            $this->member($workspace, $user);
            $this->sources($mission['payload']['sources'], $workspace, $user);
        }
    }

    public function synchronizeSharing(array $mission, WorkspaceEntity $workspace, UserEntity $owner): void
    {
        $origin = 'mission:' . $mission['id'];
        $repository = $this->em->getRepository(\Access\Domain\Entities\ResourceAccessGrantEntity::class);
        foreach ($repository->findBy(['originKey' => $origin]) as $grant) { $this->em->remove($grant); }
        $this->em->flush();
        foreach ($mission['payload']['collaborators'] as $id) {
            if ($id === $mission['owner_id']) { continue; }
            $this->em->persist(new \Access\Domain\Entities\ResourceAccessGrantEntity($workspace,
                \Access\Domain\ValueObjects\ResourceType::AGENT_MISSION, new Id($mission['id']),
                \Access\Domain\ValueObjects\PrincipalType::USER, new Id($id), \Access\Domain\ValueObjects\AccessRole::EDITOR, $owner, $origin));
        }
        $this->em->flush(); $this->access->invalidateCache();
    }
    private function connections(array $mission, WorkspaceEntity $workspace): void
    {
        foreach (array_keys($mission['payload']['configuration']['connections'] ?? []) as $tool) { $this->connections->resolve($mission, $tool, $workspace); }
    }
    public function canEdit(object $resource, UserEntity $user): void
    {
        $this->access->invalidateCache();
        if (!$this->access->isGranted(AccessCapability::CREATE_CHILD, $user, $resource)) { throw new MissionException('resource_write_forbidden', 403); }
    }
}
