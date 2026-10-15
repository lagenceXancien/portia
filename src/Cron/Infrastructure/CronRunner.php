<?php

declare(strict_types=1);

namespace Cron\Infrastructure;

use Cron\Domain\Events\CronEvent;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the scheduled tasks one by one (C2-36). A task that fails is logged
 * as an alert and the following tasks still run: before, one exception
 * ended the whole tick and silently stopped every later task.
 */
final class CronRunner
{
    public function __construct(
        private ListenerProviderInterface $listeners,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return list<string> The names of the tasks that failed, empty when all ran. */
    public function run(CronEvent $event): array
    {
        $failed = [];

        foreach ($this->listeners->getListenersForEvent($event) as $listener) {
            $name = $this->nameOf($listener);

            try {
                $listener($event);
            } catch (Throwable $error) {
                $failed[] = $name;
                $this->logger?->critical('Scheduled task failed, the next tasks still run.', [
                    'event' => 'cron_listener_failed',
                    'listener' => $name,
                    'exception' => $error,
                ]);
            }
        }

        return $failed;
    }

    private function nameOf(callable $listener): string
    {
        if (is_object($listener)) {
            return get_class($listener);
        }

        if (is_array($listener)) {
            $target = $listener[0];

            return (is_object($target) ? get_class($target) : $target) . '::' . $listener[1];
        }

        return is_string($listener) ? $listener : get_debug_type($listener);
    }
}
