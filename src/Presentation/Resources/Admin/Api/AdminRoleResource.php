<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use JsonSerializable;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\AdminRoleEntity;

/** A back-office role for the roles screen (custom admin roles, lot 3). */
class AdminRoleResource implements JsonSerializable
{
    public function __construct(private AdminRoleEntity $role, private ?int $accounts = null)
    {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $role = $this->role;

        return [
            'id' => $role->getId(),
            'name' => $role->getName(),
            'description' => $role->getDescription(),
            'is_system' => $role->isSystem(),
            'permissions' => $role->getPermissions(),
            'accounts' => $this->accounts,
            'created_at' => new DateTimeResource($role->getCreatedAt()),
            'updated_at' => new DateTimeResource($role->getUpdatedAt()),
        ];
    }
}
