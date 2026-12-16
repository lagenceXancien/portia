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
use User\Domain\Repositories\AdminRoleRepositoryInterface;

/** Every role with the number of accounts that hold it. */
#[Route(path: '/', method: RequestMethod::GET)]
final class ListRolesRequestHandler extends RolesApi implements RequestHandlerInterface
{
    public function __construct(private AdminRoleRepositoryInterface $roles)
    {
    }

    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $data = [];
        foreach ($this->roles->all() as $role) {
            $data[] = new AdminRoleResource($role, $this->roles->countAccounts($role));
        }

        return new JsonResponse(['data' => $data]);
    }
}
