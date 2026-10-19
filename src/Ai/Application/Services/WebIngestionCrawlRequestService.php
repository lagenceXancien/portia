<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Validates and reserves a durable crawl request before provider egress.
 */
final class WebIngestionCrawlRequestService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchUrlGuard $urlGuard,
        private WebIngestionBillingService $billing,
        private WebIngestionOperationService $operations,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     */
    public function prepare(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        int $limit,
        array $options,
    ): WebIngestionJobEntity {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        if (!$this->provider->isConfigured()) {
            throw new WebResearchRequestException(
                'Web research provider is not configured.',
            );
        }
        $limit = max(1, min($limit, 100));
        $job = new WebIngestionJobEntity(
            $folder->getWorkspace(),
            $user,
            $folder,
            $url,
            $limit,
            [],
            ['source' => 'work_folder_web_import'],
        );
        $payload = $this->payload($url, $limit, $options);
        $idempotencyKey = trim((string) (
            $options['idempotency_key']
            ?? (string) $job->getId()
        ));
        $fingerprint = $this->operations->fingerprint([
            'operation' => 'crawl',
            'payload' => $payload,
        ]);
        $model = new Model('web_research');
        $reservation = $this->billing->reserve(
            $folder->getWorkspace(),
            $this->billing->estimateProviderCost(
                $folder->getWorkspace(),
                'crawl',
                $payload,
                $model,
            ),
            $model,
            'web_crawl',
            hash('sha256', 'web_crawl:' . $idempotencyKey),
            requestFingerprint: $fingerprint,
        );
        $job->setCreditReservationId(
            $reservation?->reservationId,
        );
        $job->describe([
            'idempotency_key' => $idempotencyKey,
            'provider_payload' => $payload,
            'provider_request_key' => hash(
                'sha256',
                'web_crawl:' . $idempotencyKey . ':' . $fingerprint,
            ),
        ]);

        return $job;
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function payload(
        string $url,
        int $limit,
        array $options,
    ): array {
        $payload = [
            'url' => $url,
            'limit' => max(1, min($limit, 100)),
            'scrapeOptions' => [
                'formats' => ['markdown', 'summary'],
                'onlyMainContent' => true,
                'removeBase64Images' => true,
                'blockAds' => true,
            ],
        ];
        $pathOptions = [
            'include_paths' => 'includePaths',
            'exclude_paths' => 'excludePaths',
        ];
        foreach ($pathOptions as $input => $providerKey) {
            $values = $this->stringList($options[$input] ?? []);
            if ($values !== []) {
                $payload[$providerKey] = $values;
            }
        }

        return $payload;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $items[$item] = $item;
            }
        }

        return array_values($items);
    }
}
