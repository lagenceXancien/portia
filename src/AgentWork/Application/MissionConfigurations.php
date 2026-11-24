<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Workspace\Domain\Entities\WorkspaceEntity;
/** Immutable execution versions referencing the existing assistant/PromptKit sources. */
final class MissionConfigurations
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private RuntimeProfile $profile, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }
    public function publish(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user); $this->profile->admit((string) $workspace->getId());
        $scope = $input['scope'] ?? 'personal';
        // La portée « assistant » n'est publiée que par AssistantAgentMode, sur
        // un assistant dont l'appelant a déjà prouvé qu'il peut le modifier.
        // Son audience est celle de l'assistant, pas celle d'un catalogue.
        if (!in_array($scope, ['personal', 'workspace', 'platform', 'assistant'], true) || ($scope === 'workspace' && !$workspace->getOwner()->getId()->equals($user->getId()))
            || ($scope === 'platform' && !$user->canAdmin(AdminPermission::AGENTS_MANAGE))) {
            throw new MissionException('configuration_publication_forbidden', 403);
        }
        $definition = array_intersect_key($input['definition'] ?? [], array_flip(['model', 'instructions', 'sources', 'tools']));
        $modelName = (string) ($definition['model'] ?? '');
        $model = $this->profile->model($modelName);
        if (!is_array($definition['sources'] ?? []) || !is_array($definition['tools'] ?? [])) { throw new MissionException('invalid_configuration', 422); }
        $this->access->sources($definition['sources'] ?? [], $workspace, $user);
        if ($scope === 'platform' && ($definition['sources'] ?? []) !== []) { throw new MissionException('platform_configuration_cannot_embed_workspace_sources', 422); }
        if (array_diff($definition['tools'] ?? [], array_keys($model['tools'] ?? []))) { throw new MissionException('tool_not_published', 422); }
        $executionProfile = ['model' => $modelName, 'profile' => $model,
            'combination_fingerprint' => RuntimeProfile::combination($modelName, $model),
            'components_fingerprint' => MissionStore::fingerprint([
                'environment' => $model['environment'] ?? ['type' => 'none'],
                'tools' => $model['tools'] ?? [], 'native_tools' => $model['native_tools'] ?? [],
                'skills' => $model['skills'] ?? [], 'plugins' => $model['plugins'] ?? [],
                'dependencies' => $model['dependencies'] ?? [],
            ])];
        $payload = ['scope' => $scope, 'title' => mb_substr((string) ($input['title'] ?? 'Configuration'), 0, 100),
            'assistant_id' => $scope === 'assistant' ? (string) ($input['assistant_id'] ?? '') : null,
            'definition' => $definition, 'execution_profile' => $executionProfile,
            'version' => MissionStore::fingerprint(['definition' => $definition, 'execution_profile' => $executionProfile]),
            'previous_version_id' => $input['previous_version_id'] ?? null, 'published_at' => time()];
        $row = $this->store->create('configuration', $scope === 'platform' ? 'platform' : (string) $workspace->getId(), (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: 'published');
        if ($row['payload']['version'] !== $payload['version'] || $row['payload']['scope'] !== $scope || $row['payload']['title'] !== $payload['title']) { throw new MissionException('idempotency_payload_mismatch'); }
        return $row;
    }
    public function resolve(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $row = $this->find($id, $workspace);
        if ($row['kind'] !== 'configuration' || $row['status'] !== 'published'
            || !$this->readable($row, $workspace, $user)) { throw new MissionException('configuration_not_found', 404); }
        $snapshot = $row['payload']['execution_profile'] ?? null;
        if (!is_array($snapshot) || !is_array($snapshot['profile'] ?? null)
            || ($snapshot['model'] ?? null) !== ($row['payload']['definition']['model'] ?? null)
            || ($snapshot['combination_fingerprint'] ?? '') !== RuntimeProfile::combination((string) $snapshot['model'], $snapshot['profile'])) {
            throw new MissionException('configuration_republication_required', 409);
        }
        // Une version figée ne survit pas au retrait de sa capacité : elle
        // partirait chez le fournisseur avec un modèle que plus rien ne publie.
        try { $this->profile->model((string) $snapshot['model']); }
        catch (MissionException) { throw new MissionException('configuration_republication_required', 409); }
        $this->access->member($workspace, $user);
        $this->access->sources($row['payload']['definition']['sources'] ?? [], $workspace, $user);
        return $row;
    }

    public function visible(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user);
        $result = [];
        foreach ([...iterator_to_array($this->store->all('configuration', (string) $workspace->getId()), false), ...iterator_to_array($this->store->all('configuration', 'platform'), false)] as $row) {
            $manageable = $row['owner_id'] === (string) $user->getId()
                && ($row['workspace_id'] !== 'platform' || $user->canAdmin(AdminPermission::AGENTS_MANAGE));
            if (!($manageable && $row['status'] === 'draft')) {
                try { $row = $this->resolve($row['id'], $workspace, $user); } catch (MissionException) { continue; }
            }
            $row['can_manage'] = $manageable;
            $row['can_publish'] = $manageable && ($row['payload']['scope'] !== 'workspace' || $workspace->getOwner()->getId()->equals($user->getId()));
            $result[] = $row;
        }
        return $result;
    }
    public function draft(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user);
        $definition = $input['definition'] ?? [];
        if (!is_array($definition) || strlen(MissionStore::json($definition)) > 150000) { throw new MissionException('invalid_configuration', 422); }
        $definition = array_intersect_key($definition, array_flip(['model', 'instructions', 'sources', 'tools']));
        $payload = ['scope' => $input['scope'] ?? 'personal', 'title' => mb_substr((string) ($input['title'] ?? $this->text('My assistant', $user)), 0, 100), 'definition' => $definition];
        // Le cycle brouillon / publier / retirer ne vaut plus que pour ce qu'un
        // administrateur publie pour tous les espaces. Ce qui appartient à une
        // personne s'enregistre depuis son assistant, et c'est enregistré.
        if ($payload['scope'] !== 'platform' || !$user->canAdmin(AdminPermission::AGENTS_MANAGE)) {
            throw new MissionException('configuration_publication_forbidden', 403);
        }
        if ($payload['scope'] === 'platform' && !empty($definition['sources'])) { throw new MissionException('platform_configuration_cannot_embed_workspace_sources', 422); }
        $row = $this->store->create('configuration', $payload['scope'] === 'platform' ? 'platform' : (string) $workspace->getId(), (string) $user->getId(), 'draft:' . $user->getId() . ':' . $key, $payload, status: 'draft');
        if (MissionStore::fingerprint($row['payload']) !== MissionStore::fingerprint($payload)) { throw new MissionException('idempotency_payload_mismatch'); }
        return $row;
    }
    public function editable(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user); $row = $this->find($id, $workspace);
        if ($row['kind'] !== 'configuration' || $row['owner_id'] !== (string) $user->getId()) { throw new MissionException('configuration_not_found', 404); }
        if ($row['workspace_id'] === 'platform' && !$user->canAdmin(AdminPermission::AGENTS_MANAGE)) {
            throw new MissionException('configuration_not_found', 404);
        }
        return $row;
    }
    public function revise(array $row, WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        return $this->store->transaction(function () use ($row, $workspace, $user, $input, $key) {
            $row = $this->editable($row['id'], $workspace, $user);
            $command = $this->store->create('config_change', $row['workspace_id'], $row['owner_id'], $row['id'] . ':' . $key, ['fingerprint' => MissionStore::fingerprint($input)], $row['id']);
            if ($command['payload']['fingerprint'] !== MissionStore::fingerprint($input)) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($command['status'] === 'done') { return $this->store->get($command['payload']['result_id'], $row['workspace_id']); }
            if (!in_array($row['status'], ['draft', 'published'], true)) { throw new MissionException('configuration_withdrawn', 409); }
            if (($input['revision'] ?? null) !== $row['revision']) { throw new MissionException('configuration_changed', 409); }
            $draft = $this->draft($workspace, $user, ['scope' => $row['payload']['scope'], 'title' => $input['title'] ?? $row['payload']['title'], 'definition' => $input['definition'] ?? $row['payload']['definition']], 'revision:' . $command['id']);
            $draft['payload']['previous_version_id'] = $row['id']; $draft = $this->store->save($draft);
            if ($row['status'] === 'draft') { $row['status'] = 'withdrawn'; $this->store->save($row); }
            $command['status'] = 'done'; $command['payload']['result_id'] = $draft['id']; $this->store->save($command);
            return $draft;
        });
    }
    public function transition(string $id, WorkspaceEntity $workspace, UserEntity $user, string $action, string $key): array
    {
        return $this->store->transaction(function () use ($id, $workspace, $user, $action, $key) {
            $row = $this->editable($id, $workspace, $user);
            if (($row['payload']['scope'] ?? '') !== 'platform') { throw new MissionException('configuration_publication_forbidden', 403); }
            $command = $this->store->create('config_change', $row['workspace_id'], $row['owner_id'], $id . ':' . $key, ['action' => $action], $id);
            if (($command['payload']['action'] ?? '') !== $action) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($command['status'] === 'done') { return $this->store->get($command['payload']['result_id'], $row['workspace_id']); }
            if ($action === 'publish') {
                if ($row['status'] !== 'draft') { throw new MissionException('configuration_draft_required', 409); }
                $result = $this->publish($workspace, $user, $row['payload'], 'publication:' . $command['id']);
                $row['status'] = 'withdrawn'; $row['payload']['published_version_id'] = $result['id']; $this->store->save($row);
            } elseif ($action === 'withdraw') {
                $row['status'] = 'withdrawn'; $result = $this->store->save($row);
            } else { throw new MissionException('unsupported_configuration_action', 422); }
            $command['status'] = 'done'; $command['payload']['result_id'] = $result['id']; $this->store->save($command);
            return $result;
        });
    }
    /**
     * Qui peut lire cette version.
     *
     * Une version personnelle reste à son auteur ; une version d'espace ou de
     * plateforme est offerte à tous ; une version d'assistant suit l'assistant
     * qu'elle sert, donc sa visibilité — un assistant partagé reste utilisable
     * par les collègues à qui son propriétaire l'a ouvert.
     */
    private function readable(array $row, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        if ($row['owner_id'] === (string) $user->getId()) { return true; }
        $scope = $row['payload']['scope'] ?? 'personal';
        if (in_array($scope, ['workspace', 'platform'], true)) { return true; }

        return $scope === 'assistant'
            && $this->access->canUseAssistant($row['payload']['assistant_id'] ?? null, $workspace, $user);
    }

    private function find(string $id, WorkspaceEntity $workspace): array
    {
        try { return $this->store->get($id, (string) $workspace->getId()); }
        catch (MissionException $e) { if ($e->reason !== 'mission_resource_not_found') throw $e; return $this->store->get($id, 'platform'); }
    }
}
