<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Authorization\AdminRoleCatalogue;
use Presentation\Resources\Admin\Api\AdminRoleResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;

/** A role's page: its rights, grouped as the admin menu, and its accounts (custom admin roles, lot 3). */
#[Route(path: '/roles/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/roles/new', method: RequestMethod::GET)]
final class RoleView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private AdminRoleRepositoryInterface $roles,
        private AdminRoleCatalogue $catalogue = new AdminRoleCatalogue(),
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $data = ['catalogue' => $this->catalogue->describe()];
        $identifier = $request->getAttribute('id');
        if ($identifier) {
            try {
                $role = $this->roles->ofId(new Id((string) $identifier));
            } catch (AdminRoleNotFoundException) {
                return new RedirectResponse('/admin/roles');
            }
            $data['role'] = new AdminRoleResource($role, $this->roles->countAccounts($role));
        }

        return new ViewResponse('/templates/admin/role.twig', $data);
    }
}
