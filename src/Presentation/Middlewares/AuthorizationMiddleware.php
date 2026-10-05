<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

class AuthorizationMiddleware implements MiddlewareInterface
{
    /** Routes reachable without an account: the authentication API (C2-35). */
    private const PUBLIC_PREFIXES = ['/api/auth'];

    /** Routes reserved to administrators (C2-35). */
    private const ADMINISTRATION_PREFIXES = ['/admin'];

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

        // The prefixes are compared with the start of the path, never
        // searched inside it: "/api/x/auth/y" is not an authentication
        // route and "/app/administration" is not the administration (C2-35).
        if ($this->startsWithOneOf($path, self::PUBLIC_PREFIXES)) {
            return $handler->handle($request);
        }

        if (!$user) {
            throw new UnauthorizedException();
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            throw new UnauthorizedException();
        }

        if ($this->startsWithOneOf($path, self::ADMINISTRATION_PREFIXES) && $user->getRole() !== Role::ADMIN) {
            throw new UnauthorizedException();
        }

        return $handler->handle($request);
    }

    /** @param list<string> $prefixes */
    private function startsWithOneOf(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
