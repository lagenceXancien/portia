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

final class SiteMap extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'site_map';

    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchResultNormalizer $normalizer,
        private WebResearchUrlGuard $urlGuard,
        private CostCalculator $calc,
        #[Inject('option.features.tools.site_map.is_enabled')]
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
        return 'Discovers public URLs from a website for controlled import previews. This tool is intended for ingestion workflows, not general chat browsing.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'description' => 'Public website URL to map.'],
                'limit' => ['type' => 'integer', 'description' => 'Maximum number of URLs to return. Defaults to 50.'],
                'search' => ['type' => 'string', 'description' => 'Optional search filter for URLs on the site.'],
                'sitemap' => ['type' => 'string', 'description' => 'Optional sitemap URL.'],
                'include_subdomains' => ['type' => 'boolean', 'description' => 'Include subdomains in map results.'],
                'ignore_query_parameters' => ['type' => 'boolean', 'description' => 'Ignore URL query parameters while mapping.'],
                'ignore_cache' => ['type' => 'boolean', 'description' => 'Bypass provider cache.'],
            ],
            'required' => ['url'],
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
                'Not enough credit for site mapping. Answer without it and tell the user.',
                previous: $error
            );
        }

        try {
            $url = $this->urlGuard->assertPublicHttpUrl((string) ($params['url'] ?? ''));
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), previous: $exception);
        }

        $limit = max(1, min((int) ($params['limit'] ?? 50), 100));
        $payload = [
            'url' => $url,
            'limit' => $limit,
        ];

        if (isset($params['search']) && trim((string) $params['search']) !== '') {
            $payload['search'] = trim((string) $params['search']);
        }
        if (isset($params['sitemap']) && trim((string) $params['sitemap']) !== '') {
            $payload['sitemap'] = trim((string) $params['sitemap']);
        }
        if (($params['include_subdomains'] ?? false) === true) {
            $payload['includeSubdomains'] = true;
        }
        if (($params['ignore_query_parameters'] ?? false) === true) {
            $payload['ignoreQueryParameters'] = true;
        }
        if (($params['ignore_cache'] ?? false) === true) {
            $payload['ignoreCache'] = true;
        }

        try {
            $response = $this->provider->map($payload);
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), $exception->statusCode ?? 0, $exception);
        }

        return new CallResponse(
            $this->normalizer->map($response, ['url' => $url, 'limit' => $limit]),
            $this->calc->calculate($response->creditsUsed > 0 ? $response->creditsUsed : 1, new Model('web_research')),
        );
    }
}
