<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Title;
use Dataset\Domain\ValueObjects\Url;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

final class WebIngestionService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchUrlGuard $urlGuard,
        private DataUnitRepositoryInterface $dataUnits,
        private WorkFolderLinkRepositoryInterface $links,
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        private EventDispatcherInterface $dispatcher,

        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',

        #[Inject('option.billing.charge_for_data_units')]
        private bool $chargeForDataUnits = true,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?WorkspaceCreditLedger $ledger = null,
    ) {}

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function preview(string $url, array $options = []): array
    {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $limit = max(1, min((int) ($options['limit'] ?? 50), 100));
        $payload = [
            'url' => $url,
            'limit' => $limit,
        ];

        foreach ([
            'search' => 'search',
            'sitemap' => 'sitemap',
            'include_subdomains' => 'includeSubdomains',
            'ignore_query_parameters' => 'ignoreQueryParameters',
            'ignore_cache' => 'ignoreCache',
        ] as $input => $providerKey) {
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

        $response = $this->provider->map($payload);
        $links = $response->payload['links'] ?? $response->data()['links'] ?? [];
        if (!is_array($links)) {
            $links = [];
        }

        return [
            'url' => $url,
            'limit' => $limit,
            'links' => array_values(array_slice(array_map(
                static fn($item): array => is_array($item)
                    ? [
                        'url' => $item['url'] ?? null,
                        'title' => $item['title'] ?? null,
                        'description' => $item['description'] ?? null,
                    ]
                    : ['url' => (string) $item, 'title' => null, 'description' => null],
                $links
            ), 0, $limit)),
            'provider_job_id' => $response->id,
            'warning' => $response->warning,
            'credits_used' => $response->creditsUsed,
        ];
    }

    /**
     * @param list<string> $urls
     * @param array<string,mixed> $metadata
     * @return array<int,array<string,mixed>>
     */
    public function importUrls(
        WorkFolderEntity $folder,
        UserEntity $user,
        array $urls,
        array $metadata = [],
    ): array {
        $results = [];
        foreach (array_slice($urls, 0, 100) as $url) {
            $url = $this->urlGuard->assertPublicHttpUrl($url);
            $existing = $this->findLinkedSourceByUrl($folder, $url);
            if ($existing instanceof LinkUnitEntity) {
                $results[] = [
                    'url' => $url,
                    'status' => 'already_linked',
                    'source_id' => (string) $existing->getId(),
                    'title' => $existing->getTitle()->value,
                    'credits_used' => 0,
                ];
                continue;
            }

            try {
                $response = $this->provider->scrape([
                    'url' => $url,
                    'formats' => ['markdown', 'summary'],
                    'onlyMainContent' => true,
                    'removeBase64Images' => true,
                    'blockAds' => true,
                    'timeout' => 30000,
                ]);
                $data = $response->data();
                $results[] = $this->ingestPage(
                    $folder,
                    $user,
                    $url,
                    $data,
                    [
                        ...$metadata,
                        'provider_job_id' => $response->id,
                    ],
                    $response->creditsUsed
                );
            } catch (WebResearchRequestException $exception) {
                $results[] = [
                    'url' => $url,
                    'status' => 'failed',
                    'error' => $exception->getMessage(),
                    'credits_used' => 0,
                ];
            }
        }

        $this->dataUnits->flush();

        return $results;
    }

    /**
     * @param array<string,mixed> $options
     */
    public function startCrawl(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        int $limit = 25,
        array $options = [],
    ): WebIngestionJobEntity {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $limit = max(1, min($limit, 100));

        $payload = [
            'url' => $url,
            'limit' => $limit,
            'scrapeOptions' => [
                'formats' => ['markdown', 'summary'],
                'onlyMainContent' => true,
                'removeBase64Images' => true,
                'blockAds' => true,
            ],
        ];

        foreach ([
            'include_paths' => 'includePaths',
            'exclude_paths' => 'excludePaths',
        ] as $input => $providerKey) {
            $values = $this->stringList($options[$input] ?? []);
            if ($values !== []) {
                $payload[$providerKey] = $values;
            }
        }

        $response = $this->provider->crawl($payload);
        $job = (new WebIngestionJobEntity(
            $folder->getWorkspace(),
            $user,
            $folder,
            $url,
            $limit,
            [],
            ['source' => 'work_folder_web_import']
        ))->markRunning($response->id ?? $response->payload['id'] ?? null, $response->creditsUsed);

        return $job;
    }

    public function syncCrawlJob(WebIngestionJobEntity $job): WebIngestionJobEntity
    {
        if ($job->isFinished() || !$job->getProviderJobId()) {
            return $job;
        }

        try {
            $response = $this->provider->crawlStatus($job->getProviderJobId());
            $status = (string) ($response->payload['status'] ?? '');
            if (!in_array($status, ['completed', 'done', 'finished'], true)) {
                $job->markRunning($job->getProviderJobId(), $response->creditsUsed);
                return $job;
            }

            $results = $this->importCrawlPages($job, $response->payload);
            $job->markCompleted([
                'imported_count' => count(array_filter($results, static fn(array $item): bool => $item['status'] === 'created')),
                'results' => $results,
            ], $response->creditsUsed);
        } catch (\Throwable $exception) {
            $job->markFailed($exception->getMessage());
        }

        return $job;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public function ingestPage(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $data,
        array $metadata = [],
        int $providerCredits = 0,
    ): array {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $existing = $this->findLinkedSourceByUrl($folder, $url);
        if ($existing instanceof LinkUnitEntity) {
            return [
                'url' => $url,
                'status' => 'already_linked',
                'source_id' => (string) $existing->getId(),
                'title' => $existing->getTitle()->value,
                'credits_used' => 0,
            ];
        }

        $title = trim((string) ($data['metadata']['title'] ?? $data['title'] ?? ''));
        $content = trim((string) ($data['markdown'] ?? $data['summary'] ?? $data['content'] ?? ''));
        $source = (new LinkUnitEntity(new Url($url)))
            ->setOwner($folder->getWorkspace(), $user);
        $source->setVisibility(Visibility::PRIVATE);
        if ($title !== '') {
            $source->setTitle(new Title($title));
        }

        $embeddingCost = new CreditCount(0);
        if ($content !== '') {
            $model = new Model($this->embeddingModel);
            $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
            $embedding = $service->generateEmbedding($model, $content);
            $this->store->upsert($source->getId(), $embedding->embedding);
            $embeddingCost = $embedding->cost;
            $source->setCost($embeddingCost);
            $this->deductCost($embeddingCost, $folder->getWorkspace());
        }

        $this->dataUnits->add($source);
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::SOURCE, $source->getId(), $user);
        $link->setTitle($title !== '' ? $title : null);
        $link->setMetadata([
            'origin' => $metadata['origin'] ?? 'web_import',
            'source_url' => $url,
            'provider_job_id' => $metadata['provider_job_id'] ?? null,
            'monitor_id' => $metadata['monitor_id'] ?? null,
            'changed_at' => $metadata['changed_at'] ?? null,
            'imported_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ]);
        $this->links->add($link);

        return [
            'url' => $url,
            'status' => 'created',
            'source_id' => (string) $source->getId(),
            'link_id' => (string) $link->getId(),
            'title' => $source->getTitle()->value,
            'provider_credits_used' => $providerCredits,
            'embedding_credits_used' => $embeddingCost->value,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    private function importCrawlPages(WebIngestionJobEntity $job, array $payload): array
    {
        $pages = $payload['data'] ?? [];
        if (is_array($pages) && isset($pages['pages']) && is_array($pages['pages'])) {
            $pages = $pages['pages'];
        }
        if (!is_array($pages)) {
            return [];
        }

        $results = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            $url = (string) ($page['metadata']['sourceURL'] ?? $page['url'] ?? '');
            if ($url === '') {
                continue;
            }

            $results[] = $this->ingestPage(
                $job->getFolder(),
                $job->getUser(),
                $url,
                $page,
                [
                    'origin' => 'site_crawl',
                    'provider_job_id' => $job->getProviderJobId(),
                ]
            );
        }

        $this->dataUnits->flush();

        return $results;
    }

    private function findLinkedSourceByUrl(WorkFolderEntity $folder, string $url): ?LinkUnitEntity
    {
        foreach ($this->links->filterByFolder($folder)->filterFolderLevel()->filterByType(WorkFolderLinkType::SOURCE) as $link) {
            if (!$link instanceof WorkFolderLinkEntity) {
                continue;
            }

            try {
                $unit = $this->dataUnits->ofId($link->getResourceId());
            } catch (DataUnitNotFoundException) {
                continue;
            }

            if ($unit instanceof LinkUnitEntity && $this->sameUrl($unit->getUrl()->value, $url)) {
                return $unit;
            }
        }

        return null;
    }

    private function sameUrl(string $left, string $right): bool
    {
        return $this->canonicalUrl($left) === $this->canonicalUrl($right);
    }

    private function canonicalUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }

        return strtolower((string) $parts['host']) . rtrim((string) ($parts['path'] ?? ''), '/');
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

    private function deductCost(CreditCount $cost, WorkspaceEntity $workspace): void
    {
        if ($cost->value <= 0 || !$this->chargeForDataUnits) {
            return;
        }

        $this->debit($workspace, $cost);
        $this->dispatcher->dispatch(new CreditUsageEvent($workspace, $cost));
    }

    /** Every debit goes through the credit ledger, which locks the workspace row (C2-31). */
    private function debit(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        if ($this->ledger === null) {
            $workspace->deductCredit($cost, $this->negativeBalance);

            return;
        }

        $this->ledger->apply($workspace, function () use ($workspace, $cost): void {
            $workspace->deductCredit($cost, $this->negativeBalance);
        });
    }
}
