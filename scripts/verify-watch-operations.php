<?php

declare(strict_types=1);

use Watch\Application\Services\WatchDiagnosticsService;
use Presentation\RequestHandlers\Admin\StatusViewRequestHandler;
use Presentation\RequestHandlers\Admin\Api\Watch\FailedWatchRunsRequestHandler;
use Presentation\RequestHandlers\Admin\Api\Watch\WatchDiagnosticsRequestHandler;

$root = dirname(__DIR__);
/** @var Psr\Container\ContainerInterface $container */
$container = require $root . '/bootstrap/app.php';
/** @var WatchDiagnosticsService $diagnostics */
$diagnostics = $container->get(WatchDiagnosticsService::class);
$summary = $diagnostics->summary();
foreach ([StatusViewRequestHandler::class, FailedWatchRunsRequestHandler::class, WatchDiagnosticsRequestHandler::class] as $handler) {
    $container->get($handler);
}

foreach (['watches', 'runs_24h', 'usage_30d', 'workers', 'telemetry', 'retention'] as $key) {
    if (!array_key_exists($key, $summary)) {
        throw new RuntimeException('Watch diagnostics omitted key: ' . $key);
    }
}
if (($summary['telemetry']['content_capture'] ?? null) !== false) {
    throw new RuntimeException('Watch telemetry content capture must remain disabled.');
}
foreach (['provider_requests', 'provider_credits', 'provider_duration_ms'] as $metric) {
    if (!isset($summary['usage_30d'][$metric]) || !is_int($summary['usage_30d'][$metric])) {
        throw new RuntimeException('Watch usage aggregation omitted metric: ' . $metric);
    }
}

echo sprintf(
    "Watch operations verified: active=%d failed_24h=%d workers=%d provider_credits_30d=%d\n",
    $summary['watches']['active'],
    $summary['runs_24h']['failed'],
    count($summary['workers']),
    $summary['usage_30d']['provider_credits'],
);
