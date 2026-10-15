<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Throwable;

/**
 * Claims and recovers the idempotent provider launch for one durable job.
 */
final class WebIngestionCrawlLaunchService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebIngestionBillingService $billing,
        private WebIngestionOperationService $operations,
        private WebIngestionCrawlRequestService $requests,
    ) {
    }

    public function begin(
        WebIngestionJobEntity $job,
    ): WebIngestionJobEntity {
        if ($job->getProviderJobId() !== null || $job->isFinished()) {
            return $job;
        }

        $job->markLaunching(
            (string) (
                $job->getMetadata()['provider_request_key']
                ?? hash('sha256', 'web_crawl:' . (string) $job->getId())
            ),
        );

        return $job;
    }

    public function complete(
        WebIngestionJobEntity $job,
    ): WebIngestionJobEntity {
        if (!$job->isLaunching()) {
            return $job;
        }

        try {
            $response = $this->providerResponse($job);
            $providerJobId = $response->id
                ?? $response->payload['id']
                ?? null;
            if (!is_string($providerJobId) || $providerJobId === '') {
                $this->finishInvalidResponse($job, $response);
            }
            $job->markRunning($providerJobId, $response->creditsUsed);
        } catch (Throwable $error) {
            $this->handleFailure($job, $error);
            throw $error;
        }

        return $job;
    }

    public function clear(WebIngestionJobEntity $job): void
    {
        $this->operations->clear(
            $job->getCreditReservationId(),
            $job->getWorkspace(),
        );
    }

    public function isDefinitiveRejection(Throwable $error): bool
    {
        if (!$error instanceof WebResearchRequestException) {
            return false;
        }

        $status = $error->statusCode;

        return $status !== null
            && $status >= 400
            && $status < 500
            && $status !== 408;
    }

    private function providerResponse(
        WebIngestionJobEntity $job,
    ): WebResearchResponse {
        $stored = $this->operations->result(
            $job->getCreditReservationId(),
            $job->getWorkspace(),
        );
        $storedCrawl = $stored['crawl'] ?? null;
        if (is_array($storedCrawl)) {
            return $this->decode($storedCrawl);
        }

        $payload = $job->getMetadata()['provider_payload'] ?? null;
        if (!is_array($payload)) {
            $payload = $this->requests->payload(
                $job->getUrl(),
                $job->getLimit(),
                [],
            );
        }
        $payload['idempotencyKey'] = $job->getMetadata()[
            'provider_request_key'
        ];
        $this->claimProviderCall($job);
        $response = $this->provider->crawl($payload);
        $this->operations->store(
            $job->getCreditReservationId(),
            $job->getWorkspace(),
            ['crawl' => $this->encode($response)],
        );

        return $response;
    }

    private function claimProviderCall(
        WebIngestionJobEntity $job,
    ): void {
        $reservation = $job->getCreditReservationId();
        if ($reservation === null) {
            return;
        }

        $status = $this->operations->status(
            $reservation,
            $job->getWorkspace(),
        );
        if ($status !== 'reserved') {
            throw new WebIngestionProviderCallClaimedException(
                'The crawl provider call is not safe to repeat.',
            );
        }
        $this->billing->claimProviderCall(
            $reservation,
            $job->getWorkspace(),
        );
    }

    private function finishInvalidResponse(
        WebIngestionJobEntity $job,
        WebResearchResponse $response,
    ): never {
        $model = new Model('web_research');
        $this->billing->settle(
            $job->getCreditReservationId(),
            $job->getWorkspace(),
            $this->billing->calculate(
                max(0, $response->creditsUsed),
                $model,
            ),
            $model,
        );
        $this->clear($job);
        $job->markFailed('provider_invalid_response');
        throw new WebResearchRequestException(
            'The Web crawl provider did not return a job id.',
        );
    }

    private function handleFailure(
        WebIngestionJobEntity $job,
        Throwable $error,
    ): void {
        if ($job->isFinished()) {
            return;
        }
        if ($this->isDefinitiveRejection($error)) {
            $this->billing->release(
                $job->getCreditReservationId(),
                $job->getWorkspace(),
            );
            $job->markFailed('provider_rejected');
            return;
        }
        $job->describe([
            'launch_error_code' => 'provider_acceptance_unknown',
            'launch_failed_at' => date(DATE_ATOM),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function encode(WebResearchResponse $response): array
    {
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
    private function decode(array $payload): WebResearchResponse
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
