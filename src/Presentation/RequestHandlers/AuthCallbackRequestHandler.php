<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Cookies\CsrfCookie;
use Presentation\Cookies\ReferralCookie;
use Presentation\Cookies\OAuthTransactionCookie;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\IpService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\OAuthTransactionStore;
use Throwable;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/auth/[*:provider]', method: RequestMethod::GET)]
class AuthCallbackRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private IdentityProviderFactoryInterface $factory,
        private OAuthTransactionStore $transactions,
        private IpService $ipService,
        #[Inject('option.site.user_accounts_enabled')]
        private bool $userAccountsEnabled = true,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $authenticatedUser = $request->getAttribute(UserEntity::class);
        $query = $request->getQueryParams();
        $state = $query['state'] ?? null;
        $code = $query['code'] ?? null;
        $providerKey = (string) $request->getAttribute('provider');
        if (!is_string($state) || $state === '') {
            $this->recordFailure(null, $providerKey, 'missing_state');
            return new RedirectResponse('/login?error=sso');
        }

        $browserBinding = OAuthTransactionCookie::valueFromRequest(
            $request,
            $state,
        );
        if ($browserBinding === null) {
            $this->recordFailure($state, $providerKey, 'browser_binding');
            return new RedirectResponse('/login?error=sso');
        }

        $cleanupCookie = new OAuthTransactionCookie(
            $state,
            $browserBinding,
            new \DateTimeImmutable('@1'),
            $providerKey,
        );

        try {
            $provider = $this->factory->getIdentityProvider(
                $providerKey
            );
            $transaction = $this->transactions->consume(
                $state,
                $providerKey,
                $browserBinding,
            );
        } catch (Throwable) {
            $this->recordFailure($state, $providerKey, 'transaction_invalid');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if (!is_string($code) || trim($code) === '') {
            $this->recordFailure($state, $providerKey, 'missing_code');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($transaction->isAccountLink()) {
            if (
                !$authenticatedUser instanceof UserEntity
                || $authenticatedUser->getStatus() !== Status::ACTIVE
                || $transaction->linkUserId === null
                || !$authenticatedUser->getId()->equals($transaction->linkUserId)
                || !$provider->supportsAccountLinking()
            ) {
                $this->recordFailure($state, $providerKey, 'link_denied');
                return (new RedirectResponse('/login?error=sso'))
                    ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
            }
        } elseif ($authenticatedUser instanceof UserEntity) {
            $this->recordFailure($state, $providerKey, 'session_conflict');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        try {
            $ip = $request->getAttribute(ClientIpMiddleware::class);
            $params = [];

            if (is_string($ip) && $ip !== '') {
                $params['ip'] = $ip;
            }

            $ipInfo = is_string($ip) && $ip !== ''
                ? $this->ipService->getIpInfo($ip)
                : null;
            if ($ipInfo && $ipInfo['countryCode']) {
                $params['country_code'] = $ipInfo['countryCode'];
            }

            if ($ipInfo && $ipInfo['cityName']) {
                $params['city_name'] = $ipInfo['cityName'];
            }

            $ref = $request->getCookieParams()['ref'] ?? null;
            if ($ref) {
                $params['ref'] = $ref;
            }
            $params['registration_allowed'] = $this->userAccountsEnabled;

            $user = $provider->getUser(
                $code,
                $transaction,
                $params
            );
        } catch (Throwable) {
            $this->recordFailure($state, $providerKey, 'provider_rejected');
            return (new RedirectResponse('/login?error=sso'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($transaction->isAccountLink()) {
            $this->audit?->record(
                'auth.oauth_link',
                'success',
                'user',
                (string) $user->getId()->getValue(),
                'account',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()->getId()->getValue(),
                ['provider' => $this->safeProvider($providerKey)],
            );
            return (new RedirectResponse('/app/account?linked=' . rawurlencode($providerKey)))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        if ($user->getStatus() !== Status::ACTIVE) {
            $this->recordFailure($state, $providerKey, 'inactive');
            return (new RedirectResponse('/login'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        // If user accounts are disabled, only an already-linked administrator
        // can reach this point. FederatedIdentityService refuses new accounts.
        if (!$this->userAccountsEnabled && $user->getRole() !== Role::ADMIN) {
            $this->recordFailure($state, $providerKey, 'accounts_disabled');
            return (new RedirectResponse('/login'))
                ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
        }

        $csrfToken = rtrim(strtr(
            base64_encode(random_bytes(32)),
            '+/',
            '-_'
        ), '=');
        $jwt = new UserJwt($user, UserJwt::TTL_SHORT, $csrfToken);
        $tokenString = $jwt->getJwtString();
        $cookie = new UserCookie($tokenString, $jwt->getExpiresAt());
        $csrfCookie = new CsrfCookie($csrfToken, $jwt->getExpiresAt());

        $refCookie = new ReferralCookie('');

        $this->audit?->record(
            'auth.login',
            'success',
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()->getId()->getValue(),
            [
                'method' => 'oauth',
                'provider' => $this->safeProvider($providerKey),
            ],
        );

        return (new RedirectResponse(
            $user->getRole() === Role::ADMIN ? '/admin' : '/app'
        ))
            ->withHeader('Cache-Control', 'no-store')
            ->withAddedHeader('Set-Cookie', $cookie->toHeaderValue())
            ->withAddedHeader('Set-Cookie', $csrfCookie->toHeaderValue())
            ->withAddedHeader('Set-Cookie', $refCookie->toHeaderValue(true))
            ->withAddedHeader('Set-Cookie', $cleanupCookie->toHeaderValue(true));
    }

    private function recordFailure(
        ?string $state,
        string $provider,
        string $reason,
    ): void {
        $this->audit?->record(
            'auth.oauth_callback',
            'failed',
            'anonymous',
            null,
            'oauth_transaction',
            $state,
            metadata: [
                'provider' => $this->safeProvider($provider),
                'reason' => $reason,
            ],
        );
    }

    private function safeProvider(string $provider): string
    {
        return preg_match('/\A[a-z0-9_-]{1,32}\z/D', $provider) === 1
            ? $provider
            : 'invalid';
    }
}
