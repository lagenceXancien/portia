<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\AccessScope;
use Access\Domain\ValueObjects\PublicationState;
use JsonSerializable;
use Override;

final readonly class AccessDecision implements JsonSerializable
{
    /**
     * @param array<string,bool> $capabilities
     * @param list<array{type:string,id:string,name?:string,role:string}> $inheritedFrom
     */
    public function __construct(
        public ?AccessRole $role,
        public AccessScope $scope,
        public ?AccessRole $workspaceRole,
        public PublicationState $publication,
        public array $capabilities,
        public array $inheritedFrom = [],
    ) {
    }

    public function grants(AccessCapability $capability): bool
    {
        return $this->capabilities[$capability->value] ?? false;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'scope' => strtoupper($this->scope->value),
            'workspace_role' => $this->workspaceRole === null
                ? null
                : strtoupper($this->workspaceRole->value),
            'effective_role' => $this->role === null
                ? null
                : strtoupper($this->role->value),
            'inherited_from' => $this->inheritedFrom,
            'capabilities' => $this->capabilities,
        ];
    }
}
