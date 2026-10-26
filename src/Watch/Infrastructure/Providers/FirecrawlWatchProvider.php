<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Watch\Domain\Providers\ProviderRateLimiterInterface;
use Watch\Domain\Providers\WatchCollectionProviderInterface;
use Watch\Domain\Providers\WatchCollectionRequest;
use Watch\Domain\Providers\WatchCollectionResult;
use Watch\Domain\Providers\WatchDiscoveryProviderInterface;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Domain\Providers\WatchDiscoveryResult;
use Watch\Infrastructure\Security\WatchFetchPolicy;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class FirecrawlWatchProvider implements
    WatchDiscoveryProviderInterface,
    WatchCollectionProviderInterface
{
    private FirecrawlWatchResultMapper $mapper;

    public function __construct(
        private WebResearchProviderInterface $provider,
        private WatchUrlGuard $urls,
        WatchFetchPolicy $fetchPolicy,
        private ProviderRateLimiterInterface $rateLimiter,
        private ProviderCircuitBreaker $circuitBreaker,
        private int $rateLimitPauseSeconds = 30,
    ) {
        $this->mapper = new FirecrawlWatchResultMapper($urls, $fetchPolicy);
    }

    public function name(): string
    {
        return 'firecrawl';
    }

    public function isConfigured(): bool
    {
        return $this->provider->isConfigured();
    }

    public function maximumDiscoveryCredits(int $maxResults): int
    {
        return $this->provider->estimateMaximumCredits('search', [
            'limit' => $maxResults,
        ]);
    }

    public function maximumCollectionCredits(): int
    {
        return $this->provider->estimateMaximumCredits('scrape');
    }

    public function discover(
        WatchDiscoveryRequest $request,
    ): WatchDiscoveryResult {
        $this->rateLimiter->consume(
            $this->name(),
            $request->tenantKey,
            60,
            60,
        );
        $started = hrtime(true);
        $response = $this->circuitBreaker->execute(
            $this->name(),
            fn() => $this->provider->search([
                'query' => trim($request->query),
                'limit' => $request->maxResults,
            ]),
        );

        return $this->mapper->discovery(
            $response->data(),
            $response->creditsUsed,
            $started,
            $request->maxResults,
        );
    }

    public function collect(
        WatchCollectionRequest $request,
    ): WatchCollectionResult {
        $this->rateLimiter->consume(
            $this->name(),
            $request->tenantKey,
            120,
            60,
        );
        $validated = $this->mapperUrl($request->url);
        $started = hrtime(true);
        $response = $this->circuitBreaker->execute(
            $this->name(),
            fn() => $this->scrapeWithinRateLimit($validated),
        );

        return $this->mapper->collection(
            $response->data(),
            $response->creditsUsed,
            $response->id,
            $started,
            $validated,
        );
    }

    /**
     * Firecrawl refuse au-delà d'une dizaine de pages par minute sur l'offre
     * actuelle : une veille de 15 sources perdait les 5 dernières (24/09). Un
     * refus 429 attend et réessaie, sans compter comme une panne du fournisseur.
     * ponytail: pause fixe, lire Retry-After si le client HTTP l'expose un jour.
     */
    private function scrapeWithinRateLimit(string $url): WebResearchResponse
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                // maxAge 0: a fresh read. Firecrawl's default serves a copy up to two days old,
                // so a page watch never saw a change younger than that (trou n°14, 26/10).
                return $this->provider->scrape([
                    'url' => $url, 'formats' => ['markdown'], 'onlyMainContent' => true, 'maxAge' => 0,
                ]);
            } catch (WebResearchRequestException $error) {
                if ($error->statusCode !== 429 || $attempt > 2) { throw $error; }
                sleep($this->rateLimitPauseSeconds);
            }
        }
    }

    private function mapperUrl(string $url): string
    {
        return $this->urls
            ->revalidatePinned($this->urls->validate($url))
            ->url;
    }
}
