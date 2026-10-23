<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Presentation\Authorization\AdminRoutePermissions;
use Presentation\Exceptions\ForbiddenException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;

class AuthorizationMiddleware implements MiddlewareInterface
{
    public function __construct(private AdminRoutePermissions $routes = new AdminRoutePermissions())
    {
    }

    /**
     * @param ServerRequestInterface $request 
     * @param RequestHandlerInterface $handler 
     * @return ResponseInterface 
     * @throws HttpException 
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();

        // Le début du chemin, jamais une sous-chaîne : « /api/x/auth/y » ouvrait
        // la route aux anonymes (audit Infosoluces C2-35).
        if (self::under($path, '/api/auth')) {
            return $handler->handle($request);
        }

        if (!$user) {
            throw new UnauthorizedException();
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            throw new UnauthorizedException();
        }

        if (self::under($path, '/admin')) {
            $refusal = $this->adminGates($user, $path, $request->getMethod());
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return $handler->handle($request);
    }

    /**
     * Second gate, an admin role; third gate, the role holds the right of
     * this URL (admin roles, lot 1). Null when both open.
     *
     * @throws HttpException
     */
    private function adminGates(UserEntity $user, string $path, string $method): ?ResponseInterface
    {
        // Connecté mais pas admin : une page d'admin renvoie vers l'app. Le 401
        // envoyait vers la connexion en effaçant le cookie, donc déconnectait (24/09).
        $role = $user->isAdmin() ? $user->getAdminRole() : null;
        if ($role === null) {
            if (!str_starts_with($path, '/admin/api')) {
                return new \Laminas\Diactoros\Response\RedirectResponse('/app');
            }
            throw new UnauthorizedException();
        }

        // An URL the table does not know is closed to everyone but the system role.
        $required = $this->routes->required($path, $method);
        if ($required === null ? !$role->isSystem() : !$user->canAdmin($required)) {
            throw new ForbiddenException($required);
        }

        return null;
    }

    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
