<?php

declare(strict_types=1);

namespace User\Infrastructure\Realtime;

use DomainException;
use Easy\Container\Attributes\Inject;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use InvalidArgumentException;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Override;
use Presentation\Cookies\UserCookie;
use Presentation\Jwt\UserJwt;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\Grant;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use UnexpectedValueException;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Status;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

/**
 * Lets a signed-in browser listen on the event server with its Portia session cookie, on the channel of
 * its own person only (« user:<uuid> »). Registered under « session ».
 *
 * The page must come from the site itself: the Origin header equals, exactly, the origin of the address
 * subscribers open (REALTIME_STREAM_URL). A missing or other origin, a cookie that is malformed, forged,
 * expired or revoked (logout, password change: the session version moved), a person who is no longer
 * active or was erased: a "no". The cookie is checked by the same code as a web request (UserJwt). A
 * database that cannot answer lets its exception through: the event server is told to retry later.
 *
 * The subscriber's name holds the person, the session version and the end of the cookie, so that the
 * question asked every 15 minutes, which only carries that name, can tell a session that ended.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) checks a session the way a web request does: it names the
 * cookie, the session, the person and the refusals of each
 * @SuppressWarnings(PHPMD.StaticAccess) the session cookie and its JWT are read through their own static
 * constructors, the same ones UserMiddleware uses
 */
final class SessionAuthenticator implements ConnectionAuthenticatorInterface
{
    /** A JWT: three base64url parts. Anything else is not a session, and costs no query. */
    private const JWT = '/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/';

    private const NAME = '/\A([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})_(\d{1,10})_(\d{1,10})\z/';

    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('config.realtime.enabled')]
        private bool $enabled,
        #[Inject('config.realtime.stream_url')]
        private string $streamUrl,
    ) {
    }

    #[Override]
    public function authenticate(ConnectionAttempt $attempt): ?Grant
    {
        $origin = self::originOf($this->streamUrl);
        if (!$this->enabled || $origin === null || $attempt->header('origin') !== $origin) {
            return null;
        }

        $token = self::sessionCookie($attempt->header('cookie') ?? '');
        if ($token === null) {
            return null;
        }

        try {
            // The signature alone, before anything else: whatever a malformed or forged cookie makes the
            // JWT library throw (a crafted header throws a TypeError) is a "no", never a crash of the
            // worker, and costs no query.
            UserJwt::decodeSigned($token);
        } catch (Throwable) {
            return null;
        }

        try {
            // Signed by this site: the person is read now. A database that cannot answer is not caught.
            $session = UserJwt::createFromJwtString($token);
        } catch (
            UnexpectedValueException
            | DomainException
            | InvalidArgumentException
            | UserNotFoundException
            | MicrosoftAuthenticationException
            | WorkspaceNotFoundException
        ) {
            return null;
        }

        $user = $session->user;
        if (!self::isActive($user)) {
            return null;
        }

        $person = (string) $user->getId()->getValue();
        $name = $person . '_' . $user->getSessionVersion() . '_' . $session->getExpiresAt()->getTimestamp();

        return new Grant($name, new Channel(ChannelNamespace::User, $person));
    }

    #[Override]
    public function mayContinue(string $identifier): bool
    {
        if (!$this->enabled || preg_match(self::NAME, $identifier, $parts) !== 1) {
            return false;
        }

        // The cookie the connection was opened with has ended: the browser comes back with its new one.
        if ((int) $parts[3] <= time()) {
            return false;
        }

        try {
            /** @var UserEntity $user */
            $user = $this->dispatcher->dispatch(new ReadUserCommand(new Id($parts[1])));
        } catch (UserNotFoundException) {
            return false;
        }

        return self::isActive($user) && $user->getSessionVersion() === (int) $parts[2];
    }

    /**
     * The origin a browser sends for a page of this site: scheme and host in lowercase, the port only
     * when it is not the scheme's own. Null when the address is not a web address.
     */
    public static function originOf(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $default = ['http' => 80, 'https' => 443][$scheme] ?? null;
        if ($default === null || $parts['host'] === '') {
            return null;
        }

        $port = $parts['port'] ?? $default;

        return $scheme . '://' . strtolower($parts['host']) . ($port === $default ? '' : ':' . $port);
    }

    /** The session cookie in a Cookie header, the first one as PHP reads it, or null when there is none. */
    private static function sessionCookie(string $header): ?string
    {
        $name = UserCookie::name();
        foreach (explode(';', $header) as $pair) {
            [$key, $value] = array_map('trim', explode('=', $pair, 2)) + ['', ''];
            if ($key === $name) {
                return strlen($value) <= 4096 && preg_match(self::JWT, $value) === 1 ? $value : null;
            }
        }

        return null;
    }

    private static function isActive(UserEntity $user): bool
    {
        return $user->getStatus() === Status::ACTIVE && $user->getErasedAt() === null;
    }
}
