<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use LogicException;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class WebIngestionPreviewService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchUrlGuard $urlGuard,
        private WebIngestionPreviewReservationService $reservations,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function preview(
        string $url,
        array $options = [],
        ?WorkFolderEntity $folder = null,
    ): array {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $limit = max(1, min((int) ($options['limit'] ?? 50), 100));
        $payload = $this->payload($url, $limit, $options);
        $terms = $this->searchTerms($options['search'] ?? null);
        $queries = $terms === [] ? [null] : $terms;
        $workspace = $folder?->getWorkspace();
        $reservation = $this->reservations->reserve(
            $workspace,
            $payload,
            $queries,
            $options,
        );
        $stored = $this->reservations->replay(
            $reservation,
            $workspace,
        );
        if ($stored !== null) {
            return $stored;
        }
        $this->reservations->claim($reservation, $workspace);

        try {
            $mapped = $this->mapQueries($payload, $queries);
        } catch (WebIngestionPartialPreviewException $error) {
            $this->failPartial(
                $folder,
                $reservation,
                $url,
                $limit,
                $terms,
                $error,
            );
        } catch (Throwable $error) {
            $this->reservations->release($reservation, $workspace);
            throw $error;
        }

        $charged = $this->reservations->chargedValue(
            $workspace,
            $mapped['credits'],
        );

        $result = $this->previewResult(
            $url,
            $limit,
            $terms,
            $mapped,
            $charged,
        );
        $this->reservations->complete(
            $reservation,
            $workspace,
            $result,
            $mapped['credits'],
        );

        return $result;
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function payload(string $url, int $limit, array $options): array
    {
        $payload = ['url' => $url, 'limit' => $limit];
        $optionMap = [
            'sitemap' => 'sitemap',
            'include_subdomains' => 'includeSubdomains',
            'ignore_query_parameters' => 'ignoreQueryParameters',
            'ignore_cache' => 'ignoreCache',
        ];
        foreach ($optionMap as $input => $providerKey) {
            if (!array_key_exists($input, $options)) {
                continue;
            }

            $value = $options[$input];
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($value !== '' && $value !== null) {
                $payload[$providerKey] = $value;
            }
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<null|string> $queries
     * @return array{
     *   links:array<string,array{url:string,title:mixed,description:mixed}>,
     *   credits:int,
     *   job_id:?string,
     *   response:WebResearchResponse
     * }
     */
    private function mapQueries(array $payload, array $queries): array
    {
        $links = [];
        $credits = 0;
        $jobId = null;
        $response = null;
        $partialResult = [];
        foreach ($queries as $term) {
            try {
                $response = $this->provider->map(
                    $term === null
                        ? $payload
                        : [...$payload, 'search' => $term],
                );
            } catch (Throwable $error) {
                throw new WebIngestionPartialPreviewException(
                    $credits,
                    $partialResult,
                    $error,
                );
            }
            $jobId ??= $response->id;
            $credits += max(0, $response->creditsUsed);
            foreach ($this->linksFromResponse($response) as $link) {
                $links[$link['url']] ??= $link;
            }
            $partialResult = [
                'links' => $links,
                'credits' => $credits,
                'job_id' => $jobId,
                'warning' => $response->warning,
            ];
        }

        if (!$response instanceof WebResearchResponse) {
            throw new LogicException(
                'A preview must execute at least one map query.',
            );
        }

        return [
            'links' => $links,
            'credits' => $credits,
            'job_id' => $jobId,
            'response' => $response,
        ];
    }

    /**
     * @return list<array{url:string,title:mixed,description:mixed}>
     */
    private function linksFromResponse(WebResearchResponse $response): array
    {
        $found = $response->payload['links']
            ?? $response->data()['links']
            ?? [];
        $links = [];
        foreach (is_array($found) ? $found : [] as $item) {
            $link = is_array($item)
                ? [
                    'url' => $item['url'] ?? null,
                    'title' => $item['title'] ?? null,
                    'description' => $item['description'] ?? null,
                ]
                : [
                    'url' => (string) $item,
                    'title' => null,
                    'description' => null,
                ];
            if (is_string($link['url']) && $link['url'] !== '') {
                $links[] = $link;
            }
        }

        return $links;
    }

    /**
     * @param list<string> $terms
     * @param array<string,mixed> $mapped
     * @return array<string,mixed>
     */
    private function previewResult(
        string $url,
        int $limit,
        array $terms,
        array $mapped,
        float|int|string|null $charged,
    ): array {
        $response = $mapped['response'] ?? null;

        $result = [
            'url' => $url,
            'limit' => $limit,
            'filters' => $terms,
            'links' => array_values(array_slice(
                is_array($mapped['links'] ?? null)
                    ? $mapped['links']
                    : [],
                0,
                $limit,
            )),
            'provider_job_id' => $mapped['job_id'] ?? null,
            'warning' => $response instanceof WebResearchResponse
                ? $response->warning
                : ($mapped['warning'] ?? null),
            'credits_used' => (int) ($mapped['credits'] ?? 0),
            'credits_charged' => $charged,
        ];

        return $result;
    }

    /**
     * @param list<string> $terms
     * @return never
     */
    private function failPartial(
        ?WorkFolderEntity $folder,
        mixed $reservation,
        string $url,
        int $limit,
        array $terms,
        WebIngestionPartialPreviewException $error,
    ): never {
        $workspace = $folder?->getWorkspace();
        if ($error->credits <= 0) {
            $this->reservations->release($reservation, $workspace);
            throw $error->getPrevious() ?? $error;
        }

        $preview = $this->previewResult(
            $url,
            $limit,
            $terms,
            $error->result,
            $this->reservations->chargedValue(
                $workspace,
                $error->credits,
            ),
        );
        $preview['partial'] = true;
        $this->reservations->complete(
            $reservation,
            $workspace,
            $preview,
            $error->credits,
        );
        throw $error->getPrevious() ?? $error;
    }

    /**
     * @return list<string>
     */
    private function searchTerms(mixed $value): array
    {
        $parts = is_array($value)
            ? $value
            : (is_string($value) ? explode(',', $value) : []);
        if ($parts === []) {
            return [];
        }

        $terms = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $terms[mb_strtolower($part)] = $part;
            }
        }

        return array_values(array_slice($terms, 0, 5));
    }
}
