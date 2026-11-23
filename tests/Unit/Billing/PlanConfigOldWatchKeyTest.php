<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;

/** Plans saved while the old Veille existed still carry a `watch` block: they keep loading. */
final class PlanConfigOldWatchKeyTest extends TestCase
{
    public function testAPlanWithTheOldWatchBlockStillLoads(): void
    {
        $config = new PlanConfig([
            'watch' => ['is_enabled' => true, 'active_watch_cap' => 5, 'max_sources_per_run' => 50],
            'routines' => ['max_runs_per_day' => 7],
        ]);

        $json = json_decode((string) json_encode($config), true);

        self::assertSame(7, $json['routines']['max_runs_per_day']);
        self::assertArrayNotHasKey('watch', $json);
    }
}
