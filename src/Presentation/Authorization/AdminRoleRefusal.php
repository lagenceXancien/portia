<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Throwable;
use User\Domain\Exceptions\AdminRoleRefusedException;

/**
 * A refused admin role change as the API answers it (custom admin roles,
 * lot 3): a fixed message, the reason as `code`, its details beside it.
 */
final class AdminRoleRefusal
{
    private const ANSWERS = [
        'system_role' => [StatusCode::CONFLICT, 'The system role cannot be modified.'],
        'last_super_admin' => [StatusCode::CONFLICT, 'At least one active super administrator must remain.'],
        'own_role' => [StatusCode::FORBIDDEN, 'You cannot change your own admin role.'],
        'roles_manage_required' => [StatusCode::FORBIDDEN, 'Only an administrator who manages roles can change this.'],
        'role_in_use' => [StatusCode::CONFLICT, 'This role is still given to accounts.'],
        'unknown_permission' => [StatusCode::UNPROCESSABLE_ENTITY, 'This right does not exist.'],
        'name_taken' => [StatusCode::CONFLICT, 'Another role already has this name.'],
    ];

    /** A role id that names no role: 422 on the field that sent it. */
    public function unknownRole(Throwable $cause, string $param = 'admin_role_id'): HttpException
    {
        return new HttpException('This admin role does not exist.', StatusCode::UNPROCESSABLE_ENTITY, $param, $cause);
    }

    public function toHttp(AdminRoleRefusedException $refusal, ?string $param = null): HttpException
    {
        [$status, $message] = self::ANSWERS[$refusal->reason]
            ?? [StatusCode::UNPROCESSABLE_ENTITY, 'The admin role change was refused.'];

        return new HttpException($message, $status, $param, $refusal, $refusal->reason, $refusal->details);
    }
}
