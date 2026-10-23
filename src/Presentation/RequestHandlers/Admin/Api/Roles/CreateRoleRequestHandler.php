<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Roles;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Resources\Admin\Api\AdminRoleResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminRoles;
use User\Domain\Exceptions\AdminRoleRefusedException;

#[Route(path: '/', method: RequestMethod::POST)]
final class CreateRoleRequestHandler extends RolesApi implements RequestHandlerInterface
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
            'name' => 'required|string|max:64',
            'description' => 'nullable|string|max:255',
            'permissions' => 'nullable|array',
        ]);
        $body = $this->body($request);

        try {
            $role = $this->roles->create(
                $this->actor($request),
                (string) $body['name'],
                isset($body['description']) ? (string) $body['description'] : null,
                array_values((array) ($body['permissions'] ?? [])),
            );
        } catch (AdminRoleRefusedException $refused) {
            throw $this->refusal->toHttp($refused);
        }

        return new JsonResponse(new AdminRoleResource($role, 0), StatusCode::CREATED);
    }
}
