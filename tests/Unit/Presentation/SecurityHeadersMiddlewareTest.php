<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    public function testItAddsBrowserSecurityHeadersWithoutReplacingTheResponse(): void
    {
        $expected = (new Response())->withHeader('X-Application-Test', 'preserved');
        $handler = new class ($expected) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = (new SecurityHeadersMiddleware())->process(
            new ServerRequest(),
            $handler
        );

        self::assertSame('preserved', $response->getHeaderLine('X-Application-Test'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame(
            'strict-origin-when-cross-origin',
            $response->getHeaderLine('Referrer-Policy')
        );
        self::assertStringContainsString(
            'camera=(self)',
            $response->getHeaderLine('Permissions-Policy')
        );
        self::assertStringContainsString(
            'display-capture=(self)',
            $response->getHeaderLine('Permissions-Policy')
        );

        $csp = $response->getHeaderLine('Content-Security-Policy-Report-Only');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
        self::assertStringContainsString("connect-src 'self' blob:", $csp);
        self::assertStringContainsString(
            'report-uri /security/csp-report',
            $csp
        );
        $enforced = $response->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString("base-uri 'self'", $enforced);
        self::assertStringContainsString("object-src 'none'", $enforced);
        self::assertStringContainsString("frame-ancestors 'self'", $enforced);
        self::assertStringContainsString("form-action 'self'", $enforced);
        self::assertSame(
            'avatawork-csp="/security/csp-report"',
            $response->getHeaderLine('Reporting-Endpoints')
        );
        self::assertTrue($response->hasHeader('Content-Security-Policy'));
    }

    public function testItPreservesStricterHandlerPolicies(): void
    {
        $expected = (new Response())
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; frame-ancestors 'none'",
            );
        $handler = new class ($expected) implements RequestHandlerInterface {
            public function __construct(private ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $response = (new SecurityHeadersMiddleware())->process(
            new ServerRequest(),
            $handler,
        );

        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame(
            "default-src 'none'; frame-ancestors 'none'",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    public function testApachePolicyMatchesApplicationCapturePermissions(): void
    {
        $htaccess = file_get_contents(
            dirname(__DIR__, 3) . '/public/.htaccess',
        );

        self::assertIsString($htaccess);
        self::assertStringContainsString('camera=(self)', $htaccess);
        self::assertStringContainsString('display-capture=(self)', $htaccess);
        self::assertStringContainsString('microphone=(self)', $htaccess);
        self::assertStringNotContainsString('camera=()', $htaccess);
    }
}
