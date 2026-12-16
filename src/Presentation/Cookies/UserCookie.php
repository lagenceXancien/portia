<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

class UserCookie extends Cookie
{
    private const NAME = 'user';

    /**
     * @param string $value
     * @param DateTimeInterface $expiresAt
     * @return void
     * @throws InvalidArgumentException
     */
    public function __construct(string $value, DateTimeInterface $expiresAt)
    {
        $secure = (new CookieSecurityPolicy())->isSecure();
        $domain = env('COOKIE_DOMAIN', '');
        $prefix = env('COOKIE_PREFIX', '');

        parent::__construct(
            $prefix . self::NAME,
            $value,
            $expiresAt,
            '/',
            $domain,
            secure: $secure,
            httpOnly: true,
            sameSite: 'lax',
        );
    }

    /**
     * Create an instance of this object with the
     * cookies values from the request
     *
     * @param ServerRequestInterface $req
     * @return null|UserCookie
     */
    public static function createFromRequest(
        ServerRequestInterface $req
    ): ?UserCookie {
        $cookies = $req->getCookieParams();
        $name = self::name();

        if (isset($cookies[$name])) {
            // Expiry is irrelevant when reading; placeholder is never serialized.
            return new UserCookie($cookies[$name], new DateTime('@1'));
        }

        return null;
    }

    /** The name the session cookie is sent under, prefix included. */
    public static function name(): string
    {
        return env('COOKIE_PREFIX', '') . self::NAME;
    }
}
