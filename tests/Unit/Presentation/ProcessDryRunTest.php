<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessDryRun;

/** The trial of a process (lot 3, 15/11) walks its steps in the order a run takes them. */
final class ProcessDryRunTest extends TestCase
{
    public function testTheTrialFollowsTheYesWayToTheEndAndStopsOnALoop(): void
    {
        $nodes = [
            ['id' => 'start', 'type' => 'start'], ['id' => 'a', 'type' => 'agent'], ['id' => 'v', 'type' => 'approval'],
            ['id' => 'redo', 'type' => 'task'], ['id' => 'c', 'type' => 'client'], ['id' => 'end', 'type' => 'end'],
        ];
        $edges = [
            ['from' => 'start', 'to' => 'a', 'port' => 'next'], ['from' => 'a', 'to' => 'v', 'port' => 'next'],
            ['from' => 'v', 'to' => 'redo', 'port' => 'no'], ['from' => 'v', 'to' => 'c', 'port' => 'yes'],
            ['from' => 'redo', 'to' => 'a', 'port' => 'next'], ['from' => 'c', 'to' => 'end', 'port' => 'next'],
        ];

        self::assertSame(['a', 'v', 'c'], array_column(ProcessDryRun::path($nodes, $edges), 'id'));

        $loop = [['from' => 'start', 'to' => 'a', 'port' => 'next'], ['from' => 'a', 'to' => 'v', 'port' => 'next'], ['from' => 'v', 'to' => 'a', 'port' => 'next']];
        self::assertSame(['a', 'v', 'a'], array_column(ProcessDryRun::path($nodes, $loop), 'id'));
    }
}
