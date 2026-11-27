<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminRoles;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRefusedException;

/** Never the system role; never a role still given to accounts (409 role_in_use). */
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
final class DeleteRoleRequestHandler extends RolesApi implements RequestHandlerInterface
{
    public function __construct(private AdminRoles $roles, private AdminRoleRefusal $refusal = new AdminRoleRefusal())
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->roles->delete($this->actor($request), $this->roleId($request));
        } catch (AdminRoleNotFoundException $missing) {
            throw $this->notFound($missing);
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused);
        }

        return new EmptyResponse();
    }
}
