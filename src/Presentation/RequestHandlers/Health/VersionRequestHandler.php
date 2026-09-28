<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Middlewares\UserMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * Build identity for operators. Version and build SHA are configuration
 * details (US-060): only an active administrator can read them; anyone else
 * gets a 404 that does not even confirm the route exists.
 */
#[Middleware(UserMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/version', method: RequestMethod::GET)]
final class VersionRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        #[Inject('version')]
        private string $version,
        #[Inject('build.sha')]
        private string $buildSha,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        if (
            !$user instanceof UserEntity
            || $user->getRole() !== Role::ADMIN
            || $user->getStatus() !== Status::ACTIVE
        ) {
            return new JsonResponse(
                ['message' => 'Not found.'],
                StatusCode::NOT_FOUND,
                ['Cache-Control' => 'no-store']
            );
        }

        return new JsonResponse(
            [
                'product' => 'Avatawork',
                'version' => $this->version,
                'sha' => $this->buildSha,
            ],
            headers: ['Cache-Control' => 'no-store']
        );
    }
}
