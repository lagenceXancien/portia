<?php

/**
 * Rings subscribers of the bench through the application's own publish point (SignalInterface), the
 * way a request or a cron would:
 *
 *   php tests/realtime/signal.php ring <name>             one signal on device:<name>
 *   php tests/realtime/signal.php burst <prefix> <count>  one signal on device:<prefix>0 … <prefix>N-1
 *   php tests/realtime/signal.php disconnect <name>       closes every connection of device:<name>
 */

declare(strict_types=1);

use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;

$container = require dirname(__DIR__, 2) . '/bootstrap/app.php';

/** @var SignalInterface $signal */
$signal = $container->get(SignalInterface::class);
[$action, $name, $count] = array_slice($argv, 1) + ['', '', '1'];

if ($action === 'disconnect') {
    $signal->disconnect(new Subject('device', $name));
    echo "asked to disconnect device:$name\n";
    exit(0);
}

if ($action !== 'ring' && $action !== 'burst') {
    fwrite(STDERR, "ring <name> | burst <prefix> <count> | disconnect <name>\n");
    exit(2);
}

$durations = [];
$started = microtime(true);
for ($i = 0; $i < ($action === 'burst' ? (int) $count : 1); $i++) {
    $before = microtime(true);
    $signal->ring(new Channel(ChannelNamespace::Device, $action === 'burst' ? $name . $i : $name), SignalKind::Jobs);
    $durations[] = (microtime(true) - $before) * 1000;
}
sort($durations);

echo json_encode([
    'signal' => $signal::class,
    'signals' => count($durations),
    'started_ms' => (int) round($started * 1000),
    'total_ms' => round((microtime(true) - $started) * 1000, 1),
    'median_ms' => round($durations[intdiv(count($durations), 2)], 2),
    'p95_ms' => round($durations[(int) floor(count($durations) * 0.95)] ?? end($durations), 2),
    'max_ms' => round(end($durations), 2),
]), "\n";
