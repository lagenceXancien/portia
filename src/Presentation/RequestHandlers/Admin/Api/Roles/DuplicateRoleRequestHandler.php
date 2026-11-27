<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Admin\Api\AdminRoleResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminRoles;
use User\Domain\Exceptions\AdminRoleNotFoundException;

#[Route(path: '/[uuid:id]/duplicate', method: RequestMethod::POST)]
final class DuplicateRoleRequestHandler extends RolesApi implements RequestHandlerInterface
{
    public function __construct(private AdminRoles $roles)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $copy = $this->roles->duplicate($this->actor($request), $this->roleId($request));
        } catch (AdminRoleNotFoundException $missing) {
            throw $this->notFound($missing);
        }

        return new JsonResponse(new AdminRoleResource($copy, 0), StatusCode::CREATED);
    }
}
