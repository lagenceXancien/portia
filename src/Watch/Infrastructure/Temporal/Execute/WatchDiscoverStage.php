<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Domain\ValueObjects\WatchMode;

final class WatchDiscoverStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchQuotaPolicy $quotas,
        private WatchDiscoveryCollector $collector,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        $plan = $this->context->artifact($state, WatchPipelineStage::PLAN);
        $urls = $this->context->rows($plan['urls'] ?? []);
        $usage = [];
        $errors = [];
        if ($watch->getMode() !== WatchMode::URL) {
            [$urls, $usage, $errors] = $this->collector->collect(
                $watch,
                $run,
                $plan,
                $urls,
            );
        }
        $urls = array_slice(
            $this->uniqueUrls($urls),
            0,
            $this->quotas->maxSourcesPerRun($watch),
        );
        $run->progress(WatchPipelineStage::DISCOVER, count($urls));
        $this->context->flushRuns();

        return $this->context->complete(
            $state,
            WatchPipelineStage::DISCOVER,
            ['urls' => $urls],
            ['discovered' => count($urls)],
            $usage,
            $errors,
        );
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private function uniqueUrls(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $row['url'] = $url;
            // La même page revient avec des paramètres de suivi différents (srsltid de
            // Google : trois fois la même page Lenovo le 24/09) ; une seule collecte.
            $unique[hash('sha256', self::withoutTracking($url))] ??= $row;
        }

        return array_values($unique);
    }

    private static function withoutTracking(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['query'])) { return $url; }
        parse_str($parts['query'], $query);
        $query = array_filter($query, static fn ($key) => !preg_match('/^(utm_|srsltid$|gclid$|fbclid$|msclkid$)/i', (string) $key), ARRAY_FILTER_USE_KEY);

        return strtok($url, '?') . ($query !== [] ? '?' . http_build_query($query) : '');
    }
}
