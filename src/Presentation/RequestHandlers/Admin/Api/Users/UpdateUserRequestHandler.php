<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Resources\Admin\Api\UserResource;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use User\Application\Commands\UpdateUserCommand;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRequiredException;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Domain\Entities\UserEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateUserRequestHandler extends UserApi implements
    RequestHandlerInterface
{
    /**
     * @param Validator $validator
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
        private ?BackOfficeAccessCheck $access = null,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws ValidationException
     * @throws NotFoundException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateUserCommand($request->getAttribute('id'));

        if (property_exists($payload, 'first_name')) {
            $cmd->setFirstName($payload->first_name);
        }

        if (property_exists($payload, 'last_name')) {
            $cmd->setLastName($payload->last_name);
        }

        if (property_exists($payload, 'phone_number')) {
            $cmd->setPhoneNumber($payload->phone_number ?: null);
        }

        if (property_exists($payload, 'language')) {
            $cmd->setLanguage($payload->language);
        }

        if (property_exists($payload, 'workspace_cap')) {
            $cmd->setWorkspaceCap(
                $payload->workspace_cap === null
                    ? $payload->workspace_cap
                    : (int) $payload->workspace_cap
            );
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        $this->readBackOfficeAccess($cmd, $payload);

        // The guardrails of the admin roles (lot 3): roles.manage, own role, last super administrator.
        $actor = $this->actorOf($request);
        $change = $this->access?->before($actor, (string) $request->getAttribute('id'), $payload);

        try {
            $user = $this->dispatcher->dispatch($cmd);
        } catch (UserNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (AdminRoleNotFoundException | AdminRoleRequiredException $th) {
            throw $this->adminRoleRefused($th);
        }

        if ($change !== null) {
            $this->access?->after($actor, $user, $change[1]);
        }

        if (
            property_exists($payload, 'role')
            || property_exists($payload, 'admin_role_id')
            || property_exists($payload, 'status')
        ) {
            $this->audit?->recordBestEffort(
                'admin.account_change',
                'success',
                'admin',
                $actor ? (string) $actor->getId()->getValue() : null,
                'account',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()->getId()->getValue(),
                [
                    'role_changed' => property_exists($payload, 'role'),
                    'status_changed' => property_exists($payload, 'status'),
                    'new_role' => property_exists($payload, 'role')
                        ? (int) $payload->role
                        : null,
                    'admin_role_changed' => property_exists($payload, 'admin_role_id'),
                    'new_admin_role_id' => $user->getAdminRole()?->getId()->getValue()->toString(),
                    'new_status' => property_exists($payload, 'status')
                        ? (int) $payload->status
                        : null,
                ],
            );
        }

        return new JsonResponse(
            new UserResource($user, ['workspace'])
        );
    }

    /** The ADMIN flag and the back-office role travel together (admin roles, lot 1). */
    private function readBackOfficeAccess(UpdateUserCommand $cmd, object $payload): void
    {
        // The role names the access when it is sent; the flag then follows it (lot 3).
        if (property_exists($payload, 'admin_role_id')) {
            $cmd->setAdminRoleId($payload->admin_role_id ?: null);
            return;
        }

        if (property_exists($payload, 'role')) {
            $cmd->setRole((int) $payload->role);
        }
    }

    /**
     * @param ServerRequestInterface $req
     * @return void
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'first_name' => 'string|max:50',
            'last_name' => 'string|max:50',
            'phone_number' => 'string|max:30',
            'workspace_cap' => 'integer|min:0',
            'status' => 'integer|in:' . implode(",", array_map(
                fn(Status $type) => $type->value,
                Status::cases()
            )),
            'role' => 'integer|in:' . implode(",", array_map(
                fn(Role $type) => $type->value,
                Role::cases()
            )),
            'admin_role_id' => 'nullable|uuid',
        ]);
    }
}
