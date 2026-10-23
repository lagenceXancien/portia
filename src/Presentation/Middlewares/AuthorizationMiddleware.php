<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Presentation\Authorization\AdminForbiddenPage;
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
    /**
     * @param AdminForbiddenPage|null $forbiddenPage The 403 page of the admin; without it a refused
     *     page throws like an API call (the unit tests build the middleware bare).
     */
    public function __construct(
        private AdminRoutePermissions $routes = new AdminRoutePermissions(),
        private ?AdminForbiddenPage $forbiddenPage = null,
    ) {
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
            $refusal = $this->adminGates($user, $request);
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
    private function adminGates(UserEntity $user, ServerRequestInterface $request): ?ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $isApi = self::under($path, '/admin/api');
        // Connecté mais pas admin : une page d'admin renvoie vers l'app. Le 401
        // envoyait vers la connexion en effaçant le cookie, donc déconnectait (24/09).
        $role = $user->isAdmin() ? $user->getAdminRole() : null;
        if ($role === null) {
            if (!$isApi) {
                return new \Laminas\Diactoros\Response\RedirectResponse('/app');
            }
            throw new UnauthorizedException();
        }

        // An URL the table does not know is closed to everyone but the system role.
        $required = $this->routes->required($path, $request->getMethod());
        if ($required === null ? $role->isSystem() : $user->canAdmin($required)) {
            return null;
        }
        // A page shows the 403 page in the admin layout (lot 2); the API answers in JSON.
        if (!$isApi && $this->forbiddenPage !== null) {
            return $this->forbiddenPage->render($request, $required);
        }
        throw new ForbiddenException($required);
    }

    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
