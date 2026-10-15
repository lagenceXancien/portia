<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Billing\Domain\Exceptions\UsageLimitException;
use Billing\Domain\Services\BillingService;

final class WebMonitor extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'web_monitor';

    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchResultNormalizer $normalizer,
        private WebResearchUrlGuard $urlGuard,
        private CostCalculator $calc,
        private WebMonitorRepositoryInterface $monitors,
        #[Inject('option.features.tools.web_monitor.is_enabled')]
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
        return 'Checks a monitored web page and returns a hash and summary for controlled watch workflows. It is not intended for general chat exposure.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'description' => 'Public HTTP or HTTPS URL to check.'],
                'action' => [
                    'type' => 'string',
                    'enum' => ['check', 'create'],
                    'description' => 'Use create to register a local monitor, check for a one-off page check.',
                ],
                'title' => ['type' => 'string', 'description' => 'Optional local monitor title.'],
                'frequency_minutes' => ['type' => 'integer', 'description' => 'Monitor interval in minutes. Minimum 15.'],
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
                'Not enough credit for web monitoring. Answer without it and tell the user.',
                previous: $error
            );
        }

        $action = trim((string) ($params['action'] ?? 'check'));
        if ($action === 'create') {
            return $this->createMonitor($workspace, $user, $params ?? []);
        }

        try {
            $url = $this->urlGuard->assertPublicHttpUrl((string) ($params['url'] ?? ''));
            $response = $this->provider->scrape([
                'url' => $url,
                'formats' => ['summary'],
                'onlyMainContent' => true,
                'removeBase64Images' => true,
                'blockAds' => true,
                'timeout' => 30000,
            ]);
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), $exception->statusCode ?? 0, $exception);
        }

        return new CallResponse(
            $this->normalizer->monitor($response, ['url' => $url]),
            $this->calc->calculate($response->creditsUsed > 0 ? $response->creditsUsed : 1, new Model('web_research')),
        );
    }

    /**
     * @param array<string,mixed> $params
     */
    private function createMonitor(WorkspaceEntity $workspace, UserEntity $user, array $params): CallResponse
    {
        try {
            $url = $this->urlGuard->assertPublicHttpUrl((string) ($params['url'] ?? ''));
        } catch (WebResearchRequestException $exception) {
            throw new CallException($exception->getMessage(), $exception->statusCode ?? 0, $exception);
        }

        $monitor = new WebMonitorEntity(
            $workspace,
            $user,
            $url,
            trim((string) ($params['title'] ?? '')) ?: null,
            max(15, min((int) ($params['frequency_minutes'] ?? 1440), 43200)),
            ['source' => 'web_monitor_tool']
        );

        $this->monitors->add($monitor)->flush();

        return new CallResponse(
            (string) json_encode([
                'web_monitor' => [
                    'action' => 'created',
                    'monitor_id' => (string) $monitor->getId(),
                    'url' => $monitor->getUrl(),
                    'frequency_minutes' => $monitor->getFrequencyMinutes(),
                    'status' => $monitor->getStatus(),
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            new CreditCount(0),
        );
    }
}
