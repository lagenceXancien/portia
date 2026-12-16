<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Easy\Http\Message\StatusCode;
use Throwable;
use User\Domain\ValueObjects\AdminPermission;

/**
 * Signed in, in the back-office, but the role does not open this page or
 * this call: 403, naming the missing right so the admin knows what to ask.
 */
class ForbiddenException extends HttpException
{
    public function __construct(
        ?AdminPermission $permission = null,
        ?string $message = 'You do not have access to this page.',
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message,
            StatusCode::FORBIDDEN,
            null,
            $previous,
            'admin_permission_missing',
            $permission === null ? [] : ['permission' => $permission->value],
        );
    }
}
