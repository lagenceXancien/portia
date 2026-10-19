<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Throwable;
use Watch\Domain\Providers\DiscoveredSource;
use Watch\Domain\Providers\ProviderRateLimiterInterface;
use Watch\Domain\Providers\WatchDiscoveryProviderInterface;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Domain\Providers\WatchDiscoveryResult;
use Watch\Domain\Providers\WatchProviderUsage;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class SerperWatchDiscoveryProvider implements
    WatchDiscoveryProviderInterface
{
    public function __construct(
        private SerperSearchClient $search,
        private WatchUrlGuard $urls,
        private ProviderRateLimiterInterface $rateLimiter,
        private ProviderCircuitBreaker $circuitBreaker,
    ) {
    }

    public function name(): string
    {
        return 'serper';
    }

    public function isConfigured(): bool
    {
        return $this->search->isConfigured();
    }

    public function maximumDiscoveryCredits(int $maxResults): int
    {
        return min(1, max(1, $maxResults));
    }

    public function discover(
        WatchDiscoveryRequest $request,
    ): WatchDiscoveryResult {
        if (!$this->isConfigured()) {
            throw new WatchProviderException(
                'Serper provider is not configured.',
            );
        }
        $this->rateLimiter->consume(
            $this->name(),
            $request->tenantKey,
            100,
            60,
        );
        $started = hrtime(true);
        $payload = $this->circuitBreaker->execute(
            $this->name(),
            fn(): array => $this->search->search($request),
        );
        $sources = [];
        foreach (($payload['organic'] ?? []) as $position => $row) {
            $source = is_array($row)
                ? $this->source($row, (int) $position)
                : null;
            if ($source !== null) {
                $sources[] = $source;
            }
            if (count($sources) >= $request->maxResults) {
                break;
            }
        }

        return new WatchDiscoveryResult(
            $sources,
            new WatchProviderUsage(
                $this->name(),
                'discover',
                1,
                1,
                max(
                    0,
                    (int) round(
                        (hrtime(true) - $started) / 1_000_000,
                    ),
                ),
            ),
        );
    }

    /** @param array<string,mixed> $row */
    private function source(
        array $row,
        int $position,
    ): ?DiscoveredSource {
        $url = trim((string) ($row['link'] ?? ''));
        if ($url === '') {
            return null;
        }
        try {
            $url = $this->urls->validate($url)->url;
        } catch (Throwable) {
            return null;
        }

        return new DiscoveredSource(
            $url,
            $this->optionalString($row['title'] ?? null),
            $this->optionalString($row['snippet'] ?? null),
            (int) ($row['position'] ?? $position + 1),
        );
    }

    private function optionalString(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
