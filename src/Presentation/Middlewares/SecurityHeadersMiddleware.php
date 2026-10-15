<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    private const CSP_ENFORCED = [
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self'",
    ];

    private const CSP_REPORT_ONLY = [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self'",
        "script-src 'self' 'unsafe-inline' 'unsafe-eval' https:",
        "style-src 'self' 'unsafe-inline' https:",
        "img-src 'self' data: blob: https:",
        "font-src 'self' data: https:",
        "connect-src 'self' blob: https: wss:",
        "media-src 'self' data: blob: https:",
        "worker-src 'self' blob:",
        "frame-src 'self' https:",
        'report-uri /security/csp-report',
        'report-to avatawork-csp',
    ];

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $response = $handler->handle($request);

        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader(
                'Permissions-Policy',
                'camera=(self), display-capture=(self), geolocation=(), microphone=(self), payment=(self), usb=()'
            )
            ->withHeader(
                'Content-Security-Policy-Report-Only',
                implode('; ', self::CSP_REPORT_ONLY)
            )
            ->withHeader(
                'Reporting-Endpoints',
                'avatawork-csp="/security/csp-report"'
            );

        if (!$response->hasHeader('Referrer-Policy')) {
            $response = $response->withHeader(
                'Referrer-Policy',
                'strict-origin-when-cross-origin'
            );
        }

        if (!$response->hasHeader('Content-Security-Policy')) {
            $response = $response->withHeader(
                'Content-Security-Policy',
                implode('; ', self::CSP_ENFORCED)
            );
        }

        return $response;
    }
}
