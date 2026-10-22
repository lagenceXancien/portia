<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Microsoft\Application\Identity\MicrosoftDepartures;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Once a night, from 2 a.m., an account deleted or disabled in Microsoft
 * loses its workspaces (trou n°4).
 *
 * @SuppressWarnings(PHPMD.UnusedFormalParameter) the cron tick carries nothing needed here
 */
final readonly class RemoveMicrosoftDepartures
{
    public function __construct(
        private MicrosoftDepartures $departures,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $marker = dirname(__DIR__, 4) . '/var/microsoft-departures-' . date('Y-m-d') . '.done';
        if ((int) date('G') < 2 || is_file($marker)) {
            return;
        }
        // ponytail: one pass a night over every Microsoft identity; page it past a few thousand.
        try {
            $removed = $this->departures->remove();
            if (file_put_contents($marker, (string) $removed) === false) {
                $this->logger?->warning('microsoft_departures_marker_unwritable');
            }
            $this->logger?->info('microsoft_departures_checked', ['removed' => $removed]);
        } catch (Throwable $error) {
            $this->logger?->error('microsoft_departures_failed', ['error_class' => $error::class]);
        }
    }
}
