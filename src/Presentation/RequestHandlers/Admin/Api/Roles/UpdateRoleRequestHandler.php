<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Resources\Admin\Api\AdminRoleResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminRoles;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRefusedException;

/** Name, description and rights; only what is sent changes. */
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
final class UpdateRoleRequestHandler extends RolesApi implements RequestHandlerInterface
{
    public function __construct(
        private AdminRoles $roles,
        private Validator $validator,
        private AdminRoleRefusal $refusal = new AdminRoleRefusal(),
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'string|max:64',
            'description' => 'nullable|string|max:255',
            'permissions' => 'array',
        ]);
        $body = $this->body($request);

        try {
            $role = $this->roles->update(
                $this->actor($request),
                $this->roleId($request),
                isset($body['name']) ? (string) $body['name'] : null,
                array_key_exists('description', $body) ? (string) $body['description'] : null,
                array_key_exists('permissions', $body) ? array_values((array) $body['permissions']) : null,
            );
        } catch (AdminRoleNotFoundException $missing) {
            throw $this->notFound($missing);
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused);
        }

        return new JsonResponse(new AdminRoleResource($role));
    }
}
