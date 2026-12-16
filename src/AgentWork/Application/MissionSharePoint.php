<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use Microsoft\Application\Graph\DelegatedWriteContextFactory;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Write\SharePointWriteService;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Dataset\Domain\Entities\FileUnitEntity;
final class MissionSharePoint
{
    public const RECONNECT_CODES = [
        'REAUTH_REQUIRED', 'GRAPH_IDENTITY_UNAVAILABLE', 'GRAPH_SCOPE_INSUFFICIENT', 'CONSENT_REQUIRED',
    ];
    public function __construct(private MissionAccess $access, private DelegatedWriteContextFactory $contexts, private SharePointWriteService $writes, private MicrosoftDelegations $delegations) {}
    public function execute(array $mission, string $handler, array $arguments, string $operationId): array
    {
        [$workspace, $actor] = $this->access->identities($mission);
        $sources = $this->access->sources($mission['payload']['sources'], $workspace, $actor);
        $binding = $sources[$arguments['source_index'] ?? -1] ?? null;
        if (!$binding instanceof SharePointBindingEntity) { throw new MissionException('sharepoint_binding_source_required', 422); }
        $this->access->canEdit($binding->getWorkFolder(), $actor);
        $actor = $this->delegations->actor($mission['payload']['sources'][$arguments['source_index']], $workspace, $actor, $handler);
        $context = $this->contexts->create($workspace->getId(), $binding, $actor);
        $name = (string) ($arguments['name'] ?? '');
        $parent = $binding->getFolderItemId();
        // Fresh preview after the durable Avatawork approval; never reuse a token
        // that expired while waiting for a person. Existing Microsoft policy still applies.
        if ($handler === 'sharepoint_folder') {
            $preview = $this->writes->previewFolder($actor, $binding, $context, $parent, $name);
            $operation = $this->writes->createFolder($actor, $binding, $context, $preview->confirmationToken, $parent, $name, $operationId);
        } else {
            $source = $sources[$arguments['file_source_index'] ?? -1] ?? null;
            if (!$source instanceof FileUnitEntity) { throw new MissionException('selected_file_source_required', 422); }
            $mime = (string) ($arguments['mime'] ?? 'application/octet-stream');
            $preview = $this->writes->previewUpload($actor, $binding, $context, $source, $parent, $name, $mime);
            $operation = $this->writes->upload($actor, $binding, $context, $source, $preview->confirmationToken, $parent, $name, $mime, $operationId);
        }
        if ($operation->getState() !== \Microsoft\Domain\ValueObjects\SharePointWriteState::SUCCEEDED) { throw new MissionException('sharepoint_operation_requires_reconciliation'); }
        return ['operation_id' => (string) $operation->getId(), 'item_id' => $operation->getResultItemId(), 'url' => $operation->getResultWebUrl()];
    }
    /**
     * The creator's Microsoft consent expired or was withdrawn (AX Brain and
     * SharePoint, lot 6): the Agent or Routine stops and says so, instead of
     * an uncertain outcome. Null for any other Graph refusal.
     */
    public function reconnectRefusal(GraphClientException $error): ?MissionException
    {
        if (!in_array($error->publicCode, self::RECONNECT_CODES, true)) {
            return null;
        }
        return new MissionException(
            'microsoft_reconnect_required',
            409,
            'La connexion Microsoft du créateur a expiré : il doit la renouveler dans AX Brain.',
        );
    }

    public function account(array $mission, array $arguments): array
    {
        [$workspace, $actor] = $this->access->identities($mission);
        $source = $mission['payload']['sources'][$arguments['source_index'] ?? -1] ?? null;
        if (!$source) { throw new MissionException('sharepoint_binding_source_required', 422); }
        $binding = $this->access->sources([$source], $workspace, $actor)[0];
        if (!$binding instanceof SharePointBindingEntity) { throw new MissionException('sharepoint_binding_source_required', 422); }
        $actor = $this->delegations->actor($source, $workspace, $actor);
        $context = $this->contexts->create($workspace->getId(), $binding, $actor);
        return ['connection_id' => (string) $context->connectionId, 'account_id' => $context->identityObjectId?->value,
            'owner_id' => (string) $actor->getId(),
            'account_label' => $actor->getEmail()->value,
            'tenant_id' => $context->tenantId->value, 'destination' => $binding->getDisplayPath(), 'root_id' => $binding->getFolderItemId()];
    }
}
