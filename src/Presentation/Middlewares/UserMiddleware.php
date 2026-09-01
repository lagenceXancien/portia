<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use DomainException;
use Easy\Container\Attributes\Inject;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use InvalidArgumentException;
use Override;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use UnexpectedValueException;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Throwable;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\ApiKey;
use User\Infrastructure\Presence\UserPresenceRecorder;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

class UserMiddleware implements MiddlewareInterface
{
    /**
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('option.features.api.is_enabled')]
        private ?bool $isApiEnabled = null,
        #[Inject('option.features.admin_api.is_enabled')]
        private ?bool $isAdminApiEnabled = null,
        private ?UserPresenceRecorder $presenceRecorder = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        [$session, $sessionMethod] = $this->getSession($request);
        $user = $session?->user;
        $apiUser = $this->getApiUser($request);
        $workspace = $this->getWorkspace($request);

        $path = $request->getUri()->getPath();

        if ($apiUser) {
            if (str_starts_with($path, '/admin/api/')) {
                if ($this->isAdminApiEnabled) {
                    $user = $apiUser;
                    $session = null;
                    $sessionMethod = AuthenticationContext::API_KEY;
                }
            } elseif (str_starts_with($path, '/api/')) {
                if ($this->isApiEnabled) {
                    $user = $apiUser;
                    $session = null;
                    $sessionMethod = AuthenticationContext::API_KEY;
                }
            }
        }

        if ($user) {
            $request = $request->withAttribute(UserEntity::class, $user);
            $request = $request->withAttribute(
                AuthenticationContext::class,
                new AuthenticationContext($sessionMethod, $session)
            );

            if (!$workspace) {
                $workspace = $user->getCurrentWorkspace();
            }

            if ($workspace->hasUser($user)) {
                $request = $request->withAttribute(
                    WorkspaceEntity::class,
                    $workspace
                );
            }
        }

        return $handler->handle($request);
    }

    private function getApiUser(ServerRequestInterface $request): ?UserEntity
    {
        $apiKey = $this->getTokenFromApiHeader($request);

        if (!$apiKey) {
            return null;
        }

        try {
            $cmd = new ReadUserCommand(new ApiKey($apiKey));

            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch($cmd);
        } catch (\Throwable $th) {
            return null;
        }

        return $user;
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|UserEntity
     * @throws InvalidArgumentException
     * @throws UnexpectedValueException
     * @throws NoHandlerFoundException
     */
    private function getUser(ServerRequestInterface $request): ?UserEntity
    {
        [$session] = $this->getSession($request);
        return $session?->user;
    }

    /** @return array{0: ?UserJwt, 1: string} */
    private function getSession(ServerRequestInterface $request): array
    {
        $token = $this->getTokenFromAuthorizationHeader($request);
        $method = AuthenticationContext::BEARER;

        if (!$token) {
            $token = $this->getTokenFromCookie($request);
            $method = AuthenticationContext::COOKIE;
        }

        if (!$token) {
            return [null, $method];
        }

        try {
            $jwt = UserJwt::createFromJwtString($token);
        } catch (
            SignatureInvalidException
            | BeforeValidException
            | ExpiredException
            | UnexpectedValueException
            | DomainException
            | InvalidArgumentException
            | NoHandlerFoundException
            | UserNotFoundException
        ) {
            return [null, $method];
        }

        $this->presenceRecorder?->record($jwt->user);
        return [$jwt, $method];
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|string
     */
    private function getTokenFromAuthorizationHeader(
        ServerRequestInterface $request
    ): ?string {
        $header = $request->getHeaderLine('Authorization');

        if (!$header) {
            return null;
        }

        if (preg_match('/\ABearer[ \t]+(\S+)\z/Di', $header, $matches) !== 1) {
            return null;
        }

        $token = $matches[1];
        return strlen($token) <= 4096 ? $token : null;
    }

    private function getTokenFromApiHeader(
        ServerRequestInterface $request
    ): ?string {
        $header = $request->getHeaderLine('X-Api-Key');

        if (!$header) {
            return null;
        }

        return $header;
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|string
     */
    private function getTokenFromCookie(
        ServerRequestInterface $request
    ): ?string {
        $cookie = UserCookie::createFromRequest($request);
        return $cookie ? $cookie->getValue() : null;
    }

    private function getWorkspace(
        ServerRequestInterface $req
    ): ?WorkspaceEntity {
        $header = $req->getHeaderLine('X-Workspace-Id');

        if ($header) {
            try {
                $cmd = new ReadWorkspaceCommand($header);

                /** @var WorkspaceEntity $workspace */
                return $this->dispatcher->dispatch($cmd);
            } catch (Throwable) {
                // Do nothing here
            }
        }

        return null;
    }

    private function isApiRequest(ServerRequestInterface $req): bool
    {
        $path = $req->getUri()->getPath();

        return str_starts_with($path, '/api/')
            || str_starts_with($path, '/admin/api/');
    }
}
