<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use User\Application\Commands\CreateUserCommand;
use Presentation\Resources\Admin\Api\UserResource;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRequiredException;
use User\Domain\Exceptions\EmailTakenException;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateUserRequestHandler extends UserApi implements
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
        private ?BackOfficeAccessCheck $access = null,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws ValidationException
     * @throws HttpException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new CreateUserCommand(
            email: $payload->email,
            firstName: $payload->first_name,
            lastName: $payload->last_name
        );

        $cmd->setPassword($payload->password);

        if (property_exists($payload, 'phone_number')) {
            $cmd->setPhoneNumber($payload->phone_number ?: null);
        }

        if ($payload->language ?? null) {
            $cmd->setLanguage($payload->language);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        $this->readBackOfficeAccess($cmd, $payload);

        if (property_exists($payload, 'workspace_cap')) {
            $cmd->setWorkspaceCap(
                $payload->workspace_cap === null
                    ? $payload->workspace_cap
                    : (int) $payload->workspace_cap
            );
        }

        // Giving a role at creation needs admin.roles.manage too (admin roles, lot 3).
        $actor = $this->actorOf($request);
        $this->access?->beforeCreation($actor, $payload);

        try {
            $user = $this->dispatcher->dispatch($cmd);
        } catch (EmailTakenException $th) {
            throw new HttpException(
                statusCode: StatusCode::CONFLICT,
                param: 'email',
                previous: $th
            );
        } catch (AdminRoleNotFoundException | AdminRoleRequiredException $th) {
            throw $this->adminRoleRefused($th);
        }

        $this->access?->after($actor, $user, null);

        return new JsonResponse(
            new UserResource($user),
            StatusCode::CREATED
        );
    }

    /** The ADMIN flag and the back-office role travel together (admin roles, lot 1). */
    private function readBackOfficeAccess(CreateUserCommand $cmd, object $payload): void
    {
        if (property_exists($payload, 'role')) {
            $cmd->setRole((int) $payload->role);
        }

        if (property_exists($payload, 'admin_role_id')) {
            $cmd->setAdminRoleId($payload->admin_role_id ?: null);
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
            'email' => 'required|email',
            'first_name' => 'required|string|max:50',
            'last_name' => 'required|string|max:50',
            'password' => 'required|string|min:8|max:128'
                . '|regex:/\A[^\x00]*\z/D|uncommon_password',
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
