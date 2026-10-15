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
        parent::__construct(
            self::name(),
            $value,
            $expiresAt,
            '/',
            env('COOKIE_DOMAIN', ''),
            secure: env('ENVIRONMENT', 'install') === 'prod'
                || (bool) Application::make('option.site.is_secure', false),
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
