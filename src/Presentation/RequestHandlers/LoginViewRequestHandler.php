<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/login', method: RequestMethod::GET)]
class LoginViewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        if ($user) {
            return new RedirectResponse(
                $user->getRole() == Role::ADMIN ? '/admin' : '/app'
            );
        }

        $data = [
            // The demonstration account reaches the page in ENVIRONMENT=demo
            // only: anywhere else the values stay in the process (C2-18).
            'demo_account_email' => $this->isDemo() ? env('DEMO_ACCOUNT_EMAIL') : null,
            'demo_account_password' => $this->isDemo() ? env('DEMO_ACCOUNT_PASSWORD') : null,
            'identity_providers' => $this->factory->listAll(),
            'sso_error' => ($request->getQueryParams()['error'] ?? null) === 'sso',
        ];

        return new ViewResponse(
            '/templates/auth/login.twig',
            $data
        );
    }

    private function isDemo(): bool
    {
        return strtolower(trim((string) env('ENVIRONMENT', 'install'))) === 'demo';
    }
}
