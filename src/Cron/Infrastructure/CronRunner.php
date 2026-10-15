<?php

declare(strict_types=1);

namespace Cron\Infrastructure;

use Cron\Domain\Events\CronEvent;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Lance les tâches planifiées une par une. Une tâche qui échoue est journalisée
 * et les suivantes tournent quand même : avant, la première exception arrêtait
 * tout le passage, dont la libération des crédits réservés (audit C2-36).
 *
 * ponytail: une erreur SQL ferme l'EntityManager ; les tâches suivantes qui
 * touchent la base échouent alors à leur tour (journalisées) jusqu'au passage
 * suivant. Rouvrir le gestionnaire demanderait un registre Doctrine.
 */
final class CronRunner
{
    public function __construct(
        private ListenerProviderInterface $listeners,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return list<string> Les tâches en échec, vide si tout a tourné. */
    public function run(CronEvent $event): array
    {
        $failed = [];

        foreach ($this->listeners->getListenersForEvent($event) as $listener) {
            try {
                $listener($event);
            } catch (Throwable $error) {
                $failed[] = $name = self::nameOf($listener);
                $this->logger?->critical('Scheduled task failed, the next tasks still run.', [
                    'event' => 'cron_listener_failed',
                    'listener' => $name,
                    'exception' => $error,
                ]);
            }
        }

        return $failed;
    }

    private static function nameOf(callable $listener): string
    {
        if (is_array($listener)) {
            return (is_object($listener[0]) ? $listener[0]::class : $listener[0]) . '::' . $listener[1];
        }

        return is_string($listener) ? $listener : get_debug_type($listener);
    }
}
