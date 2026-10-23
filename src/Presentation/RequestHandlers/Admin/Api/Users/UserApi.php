<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Throwable;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRequiredException;

#[Path('/users')]
abstract class UserApi extends AdminApi
{
    /** The signed-in administrator, if any. */
    protected function actorOf(ServerRequestInterface $request): ?UserEntity
    {
        $actor = $request->getAttribute(UserEntity::class);

        return $actor instanceof UserEntity ? $actor : null;
    }

    /** A back-office role that does not exist, or the ADMIN flag without one: 422 on admin_role_id. */
    protected function adminRoleRefused(Throwable $cause): HttpException
    {
        $message = $cause instanceof AdminRoleRequiredException
            ? 'An admin role is required to open the back-office.'
            : 'This admin role does not exist.';

        return new HttpException($message, StatusCode::UNPROCESSABLE_ENTITY, 'admin_role_id', $cause);
    }
}
