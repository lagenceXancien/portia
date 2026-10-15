<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Billing\Domain\Services\BillingService;

final class SiteCrawl extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'site_crawl';

    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchResultNormalizer $normalizer,
        private WebResearchUrlGuard $urlGuard,
        private CostCalculator $calc,
        #[Inject('option.features.tools.site_crawl.is_enabled')]
        private ?bool $isEnabled = null,
        private ?BillingService $billing = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->isEnabled === true && $this->provider->isConfigured();
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Starts or checks a controlled multi-page website ingestion crawl. It must be used only when a destination dataset or work folder is explicit and the user has confirmed larger crawls.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'description' => 'Public website URL to crawl when starting a job.'],
                'job_id' => ['type' => 'string', 'description' => 'Existing crawl job id to check.'],
                'limit' => ['type' => 'integer', 'description' => 'Maximum pages. Defaults to 25.'],
                'include_paths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'exclude_paths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'destination_type' => [
                    'type' => 'string',
                    'enum' => ['assistant_dataset', 'work_folder'],
                    'description' => 'Explicit destination for ingestion when starting a job.',
                ],
                'destination_id' => ['type' => 'string', 'description' => 'Identifier of the assistant dataset or work folder.'],
                'confirmed_over_default_limit' => [
                    'type' => 'boolean',
                    'description' => 'Must be true when requesting more than the default 25 pages.',
                ],
            ],
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        // Provider first, cost afterwards was the rule here: a workspace at
        // zero credit could drive twenty rounds of paid calls. Check first,
        // and hand the model a result instead of failing the whole answer.
        try {
            $this->billing?->assertCanConsume($workspace, new Model('web_research'));
        } catch (InsufficientCreditsException | UsageLimitException $error) {
            throw new CallException(
                'Not enough credit for site crawling. Answer without it and tell the user.',
                previous: $error
            );
        }

        $jobId = trim((string) ($params['job_id'] ?? ''));
        if ($jobId !== '') {
            try {
                $response = $this->provider->crawlStatus($jobId);
            } catch (WebResearchRequestException $exception) {
                throw new CallException($exception->getMessage(), $exception->statusCode ?? 0, $exception);
            }

            return new CallResponse(
                $this->normalizer->crawl($response, ['job_id' => $jobId]),
                $this->calc->calculate($response->creditsUsed > 0 ? $response->creditsUsed : 1, new Model('web_research')),
            );
        }

        try {
            $url = $this->urlGuard->assertPublicHttpUrl((string) ($params['url'] ?? ''));
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), previous: $exception);
        }

        $destinationType = trim((string) ($params['destination_type'] ?? ''));
        $destinationId = trim((string) ($params['destination_id'] ?? ''));
        if (!in_array($destinationType, ['assistant_dataset', 'work_folder'], true) || $destinationId === '') {
            throw new CallException('site_crawl requires an explicit assistant dataset or work folder destination.');
        }

        $requestedLimit = max(1, (int) ($params['limit'] ?? 25));
        $confirmed = ($params['confirmed_over_default_limit'] ?? false) === true;
        if ($requestedLimit > 25 && !$confirmed) {
            throw new CallException('site_crawl requires user confirmation before crawling more than 25 pages.');
        }

        $limit = min($requestedLimit, $confirmed ? 100 : 25);
        $payload = [
            'url' => $url,
            'limit' => $limit,
            'scrapeOptions' => [
                'formats' => ['summary'],
                'onlyMainContent' => true,
                'removeBase64Images' => true,
                'blockAds' => true,
            ],
        ];

        $includePaths = $this->stringList($params['include_paths'] ?? []);
        $excludePaths = $this->stringList($params['exclude_paths'] ?? []);
        if ($includePaths !== []) {
            $payload['includePaths'] = $includePaths;
        }
        if ($excludePaths !== []) {
            $payload['excludePaths'] = $excludePaths;
        }

        try {
            $response = $this->provider->crawl($payload);
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), $exception->statusCode ?? 0, $exception);
        }

        return new CallResponse(
            $this->normalizer->crawl($response, [
                'url' => $url,
                'limit' => $limit,
                'destination' => [
                    'type' => $destinationType,
                    'id' => $destinationId,
                ],
            ]),
            $this->calc->calculate($response->creditsUsed > 0 ? $response->creditsUsed : 1, new Model('web_research')),
        );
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
