<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionReleases;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Portia app, for whoever downloads it from « Mes ordinateurs », and its new versions, for the app itself.
 *
 * No session and no key: a computer without the app has neither, and the app asks before it is linked. The
 * installers are public anyway; what makes an update trusted is its signature, which the app checks.
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/api/companion/download/[s:platform]', method: RequestMethod::GET)]
#[Route(path: '/api/companion/updates/[s:platform]/[s:arch]/[*:version]', method: RequestMethod::GET)]
final class CompanionReleaseRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CompanionReleases $releases,
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?bool $isSecure = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $platform = (string) $request->getAttribute('platform');
        if (!$this->releases->knows($platform)) {
            return new JsonResponse(['error' => 'Unknown platform.'], StatusCode::NOT_FOUND, ['Cache-Control' => 'no-store']);
        }

        $arch = $request->getAttribute('arch');
        if ($arch !== null) {
            return $this->update($platform, (string) $arch, (string) $request->getAttribute('version'), $request);
        }

        $version = $request->getQueryParams()['version'] ?? null;
        $installer = $this->releases->installer($platform, is_string($version) ? $version : null);
        // A release swapped meanwhile may be gone between the listing and the read.
        $file = $installer !== null && is_readable($installer['path']) ? fopen($installer['path'], 'rb') : false;
        if ($installer === null || $file === false) {
            return new JsonResponse(['error' => 'No version of the app to download.'], StatusCode::NOT_FOUND, ['Cache-Control' => 'no-store']);
        }

        return new PrivateFileResponse($file, $installer['name'], false);
    }

    /** What the app's updater reads: nothing (204) when it is up to date. */
    private function update(string $platform, string $arch, string $version, ServerRequestInterface $request): ResponseInterface
    {
        $update = $this->releases->updateFor($platform, $arch, $version);
        if ($update === null) {
            return new EmptyResponse(StatusCode::NO_CONTENT, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse([
            'version' => $update['version'],
            'url' => $this->base($request) . '/api/companion/download/' . $platform . '?version=' . rawurlencode($update['version']),
            'signature' => $update['signature'],
        ], StatusCode::OK, ['Cache-Control' => 'no-store']);
    }

    private function base(ServerRequestInterface $request): string
    {
        if ($this->domain) {
            return ($this->isSecure ? 'https' : 'http') . '://' . rtrim($this->domain, '/');
        }
        $uri = $request->getUri();

        return $uri->getScheme() . '://' . $uri->getAuthority();
    }
}
