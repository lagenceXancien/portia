<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PublicHttpFetcher
{
    public const DEFAULT_MAX_BYTES = 10 * 1024 * 1024;
    public const DEFAULT_TIMEOUT_SECONDS = 15;
    public const DEFAULT_MAX_REDIRECTS = 3;

    public function __construct(
        private HttpClientInterface $client,
        private WebResearchUrlGuard $guard,
    ) {
    }

    public function fetch(
        string $url,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $redirectsLeft = self::DEFAULT_MAX_REDIRECTS,
        ?array $allowedHosts = null,
        bool $requireHttps = false,
        int $maxDurationSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): PublicHttpResponse {
        try {
            return $this->doFetch(
                $url,
                $maxBytes,
                $redirectsLeft,
                $allowedHosts,
                $requireHttps,
                $maxDurationSeconds,
            );
        } catch (WebResearchRequestException $error) {
            throw $error;
        } catch (TransportExceptionInterface $error) {
            throw new WebResearchRequestException(
                'The remote resource could not be reached.',
                previous: $error,
            );
        }
    }

    private function doFetch(
        string $url,
        int $maxBytes,
        int $redirectsLeft,
        ?array $allowedHosts,
        bool $requireHttps,
        int $maxDurationSeconds,
    ): PublicHttpResponse {
        if ($maxBytes < 1) {
            throw new WebResearchRequestException('Response size limit must be positive.');
        }
        if ($maxDurationSeconds < 1) {
            throw new WebResearchRequestException('Response duration limit must be positive.');
        }

        $validated = $this->guard->validate($url);
        $this->assertAllowedTransport($validated->url, $requireHttps);
        $this->assertAllowedHost($validated->host, $allowedHosts);

        $lastTransportError = null;
        foreach ($validated->ips as $ip) {
            try {
                return $this->doFetchFromAddress(
                    $validated,
                    $ip,
                    $maxBytes,
                    $redirectsLeft,
                    $allowedHosts,
                    $requireHttps,
                    $maxDurationSeconds,
                );
            } catch (TransportExceptionInterface $error) {
                // A hostname can legitimately expose several public routes
                // (for example IPv4 plus a DNS64/NAT64 address). Pinning is
                // still required against DNS rebinding, but an unreachable
                // first route must not make a completed provider asset
                // impossible to retrieve.
                $lastTransportError = $error;
            }
        }

        throw new WebResearchRequestException(
            'The remote resource could not be reached.',
            previous: $lastTransportError,
        );
    }

    private function doFetchFromAddress(
        ValidatedPublicUrl $validated,
        string $ip,
        int $maxBytes,
        int $redirectsLeft,
        ?array $allowedHosts,
        bool $requireHttps,
        int $maxDurationSeconds,
    ): PublicHttpResponse {
        $response = $this->client->request('GET', $validated->url, [
            'max_redirects' => 0,
            'timeout' => self::DEFAULT_TIMEOUT_SECONDS,
            'max_duration' => $maxDurationSeconds,
            'resolve' => [$validated->host => $ip],
            'headers' => [
                'Accept' => 'text/html,application/pdf,text/plain,application/json,application/xml;q=0.9,*/*;q=0.1',
                'User-Agent' => 'Avatawork-SafeFetcher/1.0',
            ],
        ]);

        $status = $response->getStatusCode();
        $headers = $response->getHeaders(false);

        if ($status >= 300 && $status < 400) {
            $response->cancel();
            $location = $headers['location'][0] ?? null;
            if (!is_string($location) || $location === '' || $redirectsLeft < 1) {
                throw new WebResearchRequestException('Too many or invalid redirects.');
            }

            return $this->doFetch(
                $this->resolveRedirect($validated->url, $location),
                $maxBytes,
                $redirectsLeft - 1,
                $allowedHosts,
                $requireHttps,
                $maxDurationSeconds,
            );
        }

        if ($status < 200 || $status >= 300) {
            $response->cancel();
            // Carrying the status is what lets a caller tell a definitive
            // refusal from a transient failure. Every throw site left this
            // null, so WebIngestionCrawlLaunchService::isDefinitiveRejection()
            // could never return true and a 403 was retried like a timeout.
            throw new WebResearchRequestException(
                'Remote server returned HTTP ' . $status . '.',
                $status,
            );
        }

        $declaredLength = isset($headers['content-length'][0])
            ? (int) $headers['content-length'][0]
            : null;
        if ($declaredLength !== null && $declaredLength > $maxBytes) {
            $response->cancel();
            throw new WebResearchRequestException('Remote response is too large.');
        }

        $body = '';
        foreach ($this->client->stream($response) as $chunk) {
            if ($chunk->isTimeout()) {
                $response->cancel();
                throw new WebResearchRequestException('Remote request timed out.');
            }

            $body .= $chunk->getContent();
            if (strlen($body) > $maxBytes) {
                $response->cancel();
                throw new WebResearchRequestException('Remote response is too large.');
            }
        }

        $contentType = trim(explode(';', $headers['content-type'][0] ?? '')[0]);

        return new PublicHttpResponse($body, $contentType, $validated->url, $status);
    }

    private function assertAllowedTransport(
        string $url,
        bool $requireHttps,
    ): void {
        if (!$requireHttps) {
            return;
        }

        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
        ) {
            throw new WebResearchRequestException(
                'Remote resource must use HTTPS on the default TLS port.'
            );
        }
    }

    /**
     * @param null|list<string> $allowedHosts Exact hosts or suffixes prefixed
     *     with a dot (for example `.fal.media`).
     */
    private function assertAllowedHost(
        string $host,
        ?array $allowedHosts,
    ): void {
        if ($allowedHosts === null) {
            return;
        }

        $host = strtolower(rtrim($host, '.'));
        foreach ($allowedHosts as $allowedHost) {
            $allowedHost = strtolower(rtrim(trim($allowedHost), '.'));
            if ($allowedHost === '') {
                continue;
            }

            if ($allowedHost[0] === '.') {
                $root = ltrim($allowedHost, '.');
                if ($host === $root || str_ends_with($host, '.' . $root)) {
                    return;
                }
                continue;
            }

            if ($host === $allowedHost) {
                return;
            }
        }

        throw new WebResearchRequestException('Remote host is not allowlisted.');
    }

    private function resolveRedirect(string $base, string $location): string
    {
        if (parse_url($location, PHP_URL_SCHEME)) {
            return $location;
        }

        $parts = parse_url($base);
        if (!is_array($parts)) {
            throw new WebResearchRequestException('Invalid redirect base URL.');
        }

        $scheme = (string) ($parts['scheme'] ?? 'https');
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        if (str_starts_with($location, '/')) {
            return $scheme . '://' . $host . $port . $location;
        }

        $basePath = (string) ($parts['path'] ?? '/');
        $path = rtrim(str_replace('\\', '/', dirname($basePath)), '/');
        $segments = explode('/', $path . '/' . $location);
        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($normalized);
                continue;
            }
            $normalized[] = $segment;
        }

        return $scheme . '://' . $host . $port . '/' . implode('/', $normalized);
    }
}
