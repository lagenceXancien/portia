<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\Services\CreditReservationHandle;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One durable reservation/provider cycle for a Web page scrape.
 */
final class WebIngestionScrapeService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebResearchUrlGuard $urlGuard,
        private WebIngestionBillingService $billing,
        private WebIngestionOperationService $operations,
    ) {
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function scrape(
        WorkspaceEntity $workspace,
        string $url,
        array $metadata = [],
    ): WebIngestionScrapeResult {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $payload = $this->payload($url);
        $model = new Model('web_research');
        $reservation = $this->reserve(
            $workspace,
            $url,
            $payload,
            $metadata,
            $model,
        );
        $stored = $this->operations->result($reservation, $workspace);
        $storedScrape = $stored['scrape'] ?? null;
        if (is_array($storedScrape)) {
            return $this->replay(
                $workspace,
                $url,
                $reservation,
                $storedScrape,
                $model,
            );
        }
        if ($reservation?->isTerminal() === true) {
            throw new WebResearchRequestException(
                'The completed Web scrape result is unavailable.',
            );
        }
        $this->billing->claimProviderCall($reservation, $workspace);

        return $this->callProvider(
            $workspace,
            $url,
            $payload,
            $reservation,
            $model,
        );
    }

    public function complete(
        WebIngestionScrapeResult $scrape,
        WorkspaceEntity $workspace,
    ): void {
        $this->clear($scrape->reservationId, $workspace);
    }

    private function clear(
        ?string $reservationId,
        WorkspaceEntity $workspace,
    ): void {
        $this->operations->clear($reservationId, $workspace);
    }

    /**
     * @param array<string,mixed> $stored
     */
    private function replay(
        WorkspaceEntity $workspace,
        string $url,
        ?CreditReservationHandle $reservation,
        array $stored,
        Model $model,
    ): WebIngestionScrapeResult {
        $response = $this->response($stored);
        $readCost = $this->billing->calculate(
            max(0, $response->creditsUsed),
            $model,
        );
        if ($reservation?->isTerminal() === false) {
            $this->billing->settle(
                $reservation,
                $workspace,
                $readCost,
                $model,
            );
        }

        return $this->result($response, $readCost, $reservation, $url);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function callProvider(
        WorkspaceEntity $workspace,
        string $url,
        array $payload,
        ?CreditReservationHandle $reservation,
        Model $model,
    ): WebIngestionScrapeResult {
        $response = null;
        try {
            $response = $this->provider->scrape($payload);
            $readCost = $this->billing->calculate(
                max(0, $response->creditsUsed),
                $model,
            );
            $this->operations->store(
                $reservation,
                $workspace,
                ['scrape' => $this->responsePayload($response)],
            );
            $this->billing->settle(
                $reservation,
                $workspace,
                $readCost,
                $model,
            );

            return $this->result(
                $response,
                $readCost,
                $reservation,
                $url,
            );
        } catch (Throwable $error) {
            $this->finishFailedCall(
                $workspace,
                $reservation,
                $response,
                $model,
            );
            throw $error;
        }
    }

    private function finishFailedCall(
        WorkspaceEntity $workspace,
        ?CreditReservationHandle $reservation,
        ?WebResearchResponse $response,
        Model $model,
    ): void {
        if ($response === null) {
            $this->billing->release($reservation, $workspace);
            return;
        }

        $this->billing->settle(
            $reservation,
            $workspace,
            $this->billing->calculate(
                max(0, $response->creditsUsed),
                $model,
            ),
            $model,
        );
    }

    private function result(
        WebResearchResponse $response,
        \Billing\Domain\ValueObjects\CreditCount $readCost,
        ?CreditReservationHandle $reservation,
        string $url,
    ): WebIngestionScrapeResult {
        return new WebIngestionScrapeResult(
            $response,
            $readCost,
            $reservation?->correlationId
                ?? hash('sha256', 'web_scrape:' . $url),
            $reservation?->reservationId,
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $metadata
     */
    private function reserve(
        WorkspaceEntity $workspace,
        string $url,
        array $payload,
        array $metadata,
        Model $model,
    ): ?CreditReservationHandle {
        return $this->billing->reserve(
            $workspace,
            $this->billing->estimateProviderCost(
                $workspace,
                'scrape',
                $payload,
                $model,
            ),
            $model,
            'web_import_scrape',
            $this->operations->operationCorrelation(
                $metadata['idempotency_key'] ?? null,
                $url,
            ),
            requestFingerprint: $this->operations->fingerprint([
                'operation' => 'scrape',
                'payload' => $payload,
            ]),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(string $url): array
    {
        return [
            'url' => $url,
            'formats' => ['markdown', 'summary'],
            'onlyMainContent' => true,
            'removeBase64Images' => true,
            'blockAds' => true,
            'timeout' => 30000,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function responsePayload(
        WebResearchResponse $response,
    ): array {
        return [
            'payload' => $response->payload,
            'credits_used' => $response->creditsUsed,
            'id' => $response->id,
            'warning' => $response->warning,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function response(array $payload): WebResearchResponse
    {
        return new WebResearchResponse(
            is_array($payload['payload'] ?? null)
                ? $payload['payload']
                : [],
            (int) ($payload['credits_used'] ?? 0),
            is_string($payload['id'] ?? null)
                ? $payload['id']
                : null,
            is_string($payload['warning'] ?? null)
                ? $payload['warning']
                : null,
        );
    }
}
