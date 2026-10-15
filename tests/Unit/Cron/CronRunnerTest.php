<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunner;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\ListenerProviderInterface;
use RuntimeException;

/** Audit Infosoluces C2-36 : une tâche en échec arrêtait toutes les suivantes. */
final class CronRunnerTest extends TestCase
{
    public function testATaskThatFailsDoesNotStopTheNextOnes(): void
    {
        $ran = [];
        $listeners = [
            function () use (&$ran): void { $ran[] = 'first'; },
            function (): void { throw new RuntimeException('database down'); },
            function () use (&$ran): void { $ran[] = 'releases reserved credits'; },
        ];
        $provider = new class ($listeners) implements ListenerProviderInterface {
            public function __construct(private array $listeners) {}
            public function getListenersForEvent(object $event): iterable { return $this->listeners; }
        };

        $failed = (new CronRunner($provider))->run(new CronEvent());

        self::assertSame(['first', 'releases reserved credits'], $ran);
        self::assertSame(['Closure'], $failed);
    }
}
