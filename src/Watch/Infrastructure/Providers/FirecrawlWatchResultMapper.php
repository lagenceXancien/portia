<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Watch\Domain\Providers\CollectedPage;
use Watch\Domain\Providers\DiscoveredSource;
use Watch\Domain\Providers\WatchCollectionResult;
use Watch\Domain\Providers\WatchDiscoveryResult;
use Watch\Domain\Providers\WatchProviderUsage;
use Watch\Infrastructure\Security\WatchFetchPolicy;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class FirecrawlWatchResultMapper
{
    public function __construct(
        private WatchUrlGuard $urls,
        private WatchFetchPolicy $fetchPolicy,
    ) {
    }

    /** @param array<string,mixed> $data */
    public function discovery(
        array $data,
        int $credits,
        int $started,
        int $maximum,
    ): WatchDiscoveryResult {
        $rows = $data['web'] ?? $data;
        $sources = [];
        if (is_array($rows)) {
            foreach ($rows as $position => $row) {
                $source = is_array($row)
                    ? $this->source($row, (int) $position)
                    : null;
                if ($source !== null) {
                    $sources[] = $source;
                }
                if (count($sources) >= $maximum) {
                    break;
                }
            }
        }

        return new WatchDiscoveryResult(
            $sources,
            $this->usage('discover', $credits, $started),
        );
    }

    /** @param array<string,mixed> $data */
    public function collection(
        array $data,
        int $credits,
        ?string $requestId,
        int $started,
        string $fallbackUrl,
    ): WatchCollectionResult {
        $content = (string) (
            $data['markdown']
            ?? $data['html']
            ?? $data['content']
            ?? ''
        );
        $contentType = isset($data['markdown'])
            ? 'text/markdown'
            : 'text/html';
        $this->fetchPolicy->assertResponse($contentType, strlen($content));
        $metadata = is_array($data['metadata'] ?? null)
            ? $data['metadata']
            : [];
        // Firecrawl scrapes error pages as happily as real ones: a source
        // answering 503 came back as a "collected" document with the outage
        // text as content, the source stayed « active » and nobody was told.
        $statusCode = (int) ($metadata['statusCode'] ?? 200);
        if ($statusCode >= 400) {
            throw new WatchProviderException('Source responded with HTTP ' . $statusCode . '.');
        }
        $sourceUrl = trim((string) (
            $metadata['sourceURL']
            ?? $metadata['url']
            ?? $fallbackUrl
        ));
        $sourceUrl = $this->urls
            ->revalidatePinned($this->urls->validate($sourceUrl))
            ->url;

        return new WatchCollectionResult(
            new CollectedPage(
                $sourceUrl,
                $content,
                $contentType,
                $this->optionalString($metadata['title'] ?? null),
                $this->optionalString(
                    $metadata['publishedTime']
                    ?? $metadata['publishedDate']
                    ?? null,
                ),
                [
                    'provider_request_id' => $requestId,
                    'language' => $metadata['language'] ?? null,
                    'status_code' => $metadata['statusCode'] ?? null,
                    'image' => $this->optionalString(
                        $metadata['ogImage']
                        ?? $metadata['image']
                        ?? null,
                    ),
                    'site_name' => $this->optionalString(
                        $metadata['ogSiteName'] ?? null,
                    ),
                ],
            ),
            $this->usage('collect', $credits, $started),
        );
    }

    /** @param array<string,mixed> $row */
    private function source(
        array $row,
        int $position,
    ): ?DiscoveredSource {
        $url = trim((string) ($row['url'] ?? $row['link'] ?? ''));
        if ($url === '') {
            return null;
        }
        try {
            $url = $this->urls->validate($url)->url;
        } catch (WebResearchRequestException) {
            return null;
        }

        return new DiscoveredSource(
            $url,
            $this->optionalString($row['title'] ?? null),
            $this->optionalString(
                $row['description'] ?? $row['snippet'] ?? null,
            ),
            (int) ($row['position'] ?? $position + 1),
        );
    }

    private function usage(
        string $operation,
        int $credits,
        int $started,
    ): WatchProviderUsage {
        return new WatchProviderUsage(
            'firecrawl',
            $operation,
            1,
            $credits,
            max(0, (int) round((hrtime(true) - $started) / 1_000_000)),
        );
    }

    private function optionalString(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
