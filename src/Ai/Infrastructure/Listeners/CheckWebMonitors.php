<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Cron\Domain\Events\CronEvent;
use Throwable;

final class CheckWebMonitors
{
    public function __construct(
        private WebMonitorRepositoryInterface $monitors,
        private WebResearchProviderInterface $provider,
        private ?WebIngestionService $ingestion = null,
    ) {}

    public function __invoke(CronEvent $event): void
    {
        if (!$this->provider->isConfigured()) {
            return;
        }

        foreach ($this->monitors->dueActive(20) as $monitor) {
            $this->check($monitor);
        }

        $this->monitors->flush();
    }

    private function check(WebMonitorEntity $monitor): void
    {
        if ($this->ingestion === null) {
            $monitor->markFailed('web_ingestion_unavailable');
            return;
        }

        try {
            $scrape = $this->ingestion->scrapePage(
                $monitor->getWorkspace(),
                $monitor->getUrl(),
                [
                    'idempotency_key' => implode(':', [
                        'web_monitor',
                        (string) $monitor->getId(),
                        $monitor->getNextCheckAt()->format(DATE_ATOM),
                    ]),
                ],
            );
            $response = $scrape->response;
            $data = $response->data();
            $summary = trim((string) ($data['summary'] ?? $data['markdown'] ?? ''));
            $changed = $monitor->markChecked(
                hash('sha256', $summary),
                $this->truncate($summary),
                $response->creditsUsed
            );

            if ($changed && $monitor->getFolder()) {
                $this->ingestion->ingestScrapedPage(
                    $monitor->getFolder(),
                    $monitor->getUser(),
                    $monitor->getUrl(),
                    $data,
                    [
                        'origin' => 'web_monitor',
                        'monitor_id' => (string) $monitor->getId(),
                        'changed_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
                        'embedding_correlation' => $scrape->correlationId,
                    ],
                    $response->creditsUsed,
                    $scrape->readCost,
                    $scrape->reservationId,
                );
                return;
            }

            $this->ingestion->completeScrape(
                $scrape,
                $monitor->getWorkspace(),
            );
        } catch (InsufficientCreditsException) {
            $monitor->markFailed('insufficient_credits');
        } catch (WebResearchRequestException) {
            $monitor->markFailed('web_provider_error');
        } catch (Throwable) {
            $monitor->markFailed('web_monitor_failed');
        }
    }

    private function truncate(string $content, int $limit = 8000): string
    {
        if (strlen($content) <= $limit) {
            return $content;
        }

        return substr($content, 0, $limit) . "\n\n[Content truncated.]";
    }
}
