<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Router\Attributes\Path;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;

/**
 * /admin/api/roles: the roles screen (custom admin roles, lot 3). Every
 * route asks for admin.roles.manage, in the route table of the middleware.
 */
#[Path('/roles')]
abstract class RolesApi extends AdminApi
{
    protected function actor(ServerRequestInterface $request): UserEntity
    {
        /** @var UserEntity */
        return $request->getAttribute(UserEntity::class);
    }

    protected function roleId(ServerRequestInterface $request): Id
    {
        return new Id((string) $request->getAttribute('id'));
    }

    protected function notFound(AdminRoleNotFoundException $missing): NotFoundException
    {
        return new NotFoundException(param: 'id', previous: $missing);
    }

    /** @return array<string, mixed> */
    protected function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : (array) $body;
    }
}
