<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use Application;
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
        $cookieSecureEnv = env('COOKIE_SECURE', null);
        $secure = $cookieSecureEnv !== null
            ? filter_var($cookieSecureEnv, FILTER_VALIDATE_BOOLEAN)
            : (
                (bool) Application::make('option.site.is_secure', false)
                || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            );
        $domain = env('COOKIE_DOMAIN', '');
        $prefix = env('COOKIE_PREFIX', '');

        parent::__construct(
            $prefix . self::NAME,
            $value,
            $expiresAt,
            '/',
            $domain,
            secure: (bool) $secure,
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
        $prefix = env('COOKIE_PREFIX', '');

        if (isset($cookies[$prefix . self::NAME])) {
            // Expiry is irrelevant when reading; placeholder is never serialized.
            return new UserCookie($cookies[$prefix . self::NAME], new DateTime('@1'));
        }

        return null;
    }
}
