<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;

/**
 * What the signed-in administrator may open, for the templates: the menu
 * hides the entries the role cannot open, the pages hide the buttons it
 * cannot use (custom admin roles, lot 2). Display only: the server checks
 * every page and call in AuthorizationMiddleware whatever the page shows.
 */
final class AdminAccess
{
    private ?AdminRoleEntity $role;

    public function __construct(UserEntity $user, private AdminRoutePermissions $routes = new AdminRoutePermissions())
    {
        $this->role = $user->isAdmin() ? $user->getAdminRole() : null;
    }

    /** True when the role holds the right, given by its key: admin_can('admin.users.manage'). */
    public function can(string $key): bool
    {
        return $this->role !== null && $this->role->allowsKey($key);
    }

    /** True when the role may open this page of the admin; an unknown page opens to the system role only. */
    public function canOpen(string $url): bool
    {
        return $this->allows($this->routes->required($this->path($url), 'GET'));
    }

    /** True when the role may write on this page: its forms and buttons send a POST, PATCH or DELETE. */
    public function canWrite(string $url): bool
    {
        return $this->allows($this->routes->required($this->path($url), 'POST'));
    }

    private function allows(?AdminPermission $required): bool
    {
        if ($this->role === null) {
            return false;
        }

        return $required === null ? $this->role->isSystem() : $this->role->allows($required);
    }

    /** Menu entries are written « admin/users » or « /admin/users », sometimes with a query. */
    private function path(string $url): string
    {
        return '/' . ltrim((string) parse_url($url, PHP_URL_PATH), '/');
    }
}
