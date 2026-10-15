<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\Services\AccessResourceDescriptor;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessScope;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

final class AdminOverrideAuditService
{
    /** @var array<string,true> */
    private array $recorded = [];

    public function __construct(
        private SecurityAuditTrail $audit,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function beginRequest(): void
    {
        $this->recorded = [];
    }

    public function record(
        UserEntity $admin,
        AccessResourceDescriptor $descriptor,
        AccessScope $scope,
        ?AccessCapability $capability,
    ): void {
        // Callers now decide whether a bypass occurred, so this no longer
        // filters on scope. Doing so silenced the case that matters most: an
        // admin who is not a member of the workspace has no standing of their
        // own on a workspace-shared resource, yet the entry was dropped
        // precisely because the scope was WORKSPACE.
        $key = (string) $admin->getId() . ':' . $descriptor->type->value . ':'
            . (string) $descriptor->id . ':' . ($capability?->value ?? 'inspect');
        if (isset($this->recorded[$key])) {
            return;
        }
        $this->recorded[$key] = true;
        $this->audit->recordBestEffort(
            'access.admin_override',
            'success',
            'user',
            (string) $admin->getId(),
            $descriptor->type->value,
            (string) $descriptor->id,
            $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
            [
                'capability' => $capability?->value ?? 'inspect',
                'scope' => $scope->value,
            ],
        );
        $this->logger?->info('access_admin_override_total', [
            'metric' => 'access_admin_override_total',
            'resource_type' => $descriptor->type->value,
            'resource_id' => (string) $descriptor->id,
            'workspace_id' => $descriptor->workspace ? (string) $descriptor->workspace->getId() : null,
            'capability' => $capability?->value ?? 'inspect',
        ]);
    }
}
