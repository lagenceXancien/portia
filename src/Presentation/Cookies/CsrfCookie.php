<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use Application;
use DateTime;
use DateTimeInterface;
use Psr\Http\Message\ServerRequestInterface;

final class CsrfCookie extends Cookie
{
    private const NAME = 'csrf';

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

        parent::__construct(
            self::name(),
            $value,
            $expiresAt,
            '/',
            env('COOKIE_DOMAIN', ''),
            secure: (bool) $secure,
            httpOnly: false,
            sameSite: 'lax',
        );
    }

    public static function createFromRequest(
        ServerRequestInterface $request
    ): ?self {
        $cookies = $request->getCookieParams();
        $name = self::name();
        if (!isset($cookies[$name]) || !is_string($cookies[$name])) {
            return null;
        }

        return new self($cookies[$name], new DateTime('@1'));
    }

    public static function name(): string
    {
        return (string) env('COOKIE_PREFIX', '') . self::NAME;
    }
}
