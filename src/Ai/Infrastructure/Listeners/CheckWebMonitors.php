<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Listeners;

use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Entities\WebMonitorEntity;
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
        try {
            $response = $this->provider->scrape([
                'url' => $monitor->getUrl(),
                'formats' => ['summary'],
                'onlyMainContent' => true,
                'removeBase64Images' => true,
                'blockAds' => true,
                'timeout' => 30000,
            ]);

            $data = $response->data();
            $summary = trim((string) ($data['summary'] ?? $data['markdown'] ?? ''));
            $changed = $monitor->markChecked(
                hash('sha256', $summary),
                $this->truncate($summary),
                $response->creditsUsed
            );

            if ($changed && $monitor->getFolder() && $this->ingestion) {
                $this->ingestion->ingestPage(
                    $monitor->getFolder(),
                    $monitor->getUser(),
                    $monitor->getUrl(),
                    $data,
                    [
                        'origin' => 'web_monitor',
                        'monitor_id' => (string) $monitor->getId(),
                        'changed_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
                    ],
                    $response->creditsUsed
                );
            }
        } catch (WebResearchRequestException $exception) {
            $monitor->markFailed($exception->getMessage());
        } catch (Throwable $exception) {
            $monitor->markFailed('Unexpected monitor check failure: ' . $exception->getMessage());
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
