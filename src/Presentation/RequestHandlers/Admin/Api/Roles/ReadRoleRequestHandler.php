<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Admin\Api\AdminRoleResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;

/** One role, its rights and the accounts that hold it. */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
final class ReadRoleRequestHandler extends RolesApi implements RequestHandlerInterface
{
    public function __construct(private AdminRoleRepositoryInterface $roles)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $role = $this->roles->ofId($this->roleId($request));
        } catch (AdminRoleNotFoundException $missing) {
            throw $this->notFound($missing);
        }
        $accounts = [];
        foreach ($this->roles->accounts($role) as $user) {
            $accounts[] = [
                'id' => $user->getId(),
                'first_name' => $user->getFirstName(),
                'last_name' => $user->getLastName(),
                'status' => $user->getStatus(),
            ];
        }

        return new JsonResponse([
            'role' => new AdminRoleResource($role, $this->roles->countAccounts($role)),
            'members' => $accounts,
        ]);
    }
}
