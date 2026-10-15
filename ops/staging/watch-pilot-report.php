<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Watch\Application\Services\WatchDiagnosticsService;
use Watch\Domain\Repositories\WatchRunRepositoryInterface;

/** @param list<float|int> $values */
function watchPercentile95(array $values): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values, SORT_NUMERIC);
    $index = max(0, (int) ceil(count($values) * 0.95) - 1);
    return round((float) $values[$index], 3);
}

/** @return array<string,int> */
function watchPilotGroupedCounts(Connection $connection, string $table, string $column, DateTimeImmutable $since): array
{
    $rows = $connection->fetchAllAssociative(
        sprintf('SELECT %s AS item_status, COUNT(*) AS item_count FROM %s WHERE created_at >= :since GROUP BY %s', $column, $table, $column),
        ['since' => $since],
        ['since' => Types::DATETIME_IMMUTABLE],
    );
    $counts = [];
    foreach ($rows as $row) {
        $counts[(string) $row['item_status']] = (int) $row['item_count'];
    }
    ksort($counts);
    return $counts;
}

/** @return array<string,mixed> */
function watchPilotReport(Psr\Container\ContainerInterface $container, DateTimeImmutable $startedAt, int $expectedWatches = 20): array
{
    $now = new DateTimeImmutable();
    if ($startedAt > $now) {
        throw new InvalidArgumentException('Pilot start cannot be in the future.');
    }

    /** @var EntityManagerInterface $entityManager */
    $entityManager = $container->get(EntityManagerInterface::class);
    $connection = $entityManager->getConnection();
    /** @var WatchRunRepositoryInterface $runs */
    $runs = $container->get(WatchRunRepositoryInterface::class);
    /** @var WatchDiagnosticsService $diagnosticsService */
    $diagnosticsService = $container->get(WatchDiagnosticsService::class);
    $types = ['since' => Types::DATETIME_IMMUTABLE];
    $params = ['since' => $startedAt];

    $watchCount = (int) $connection->fetchOne(
        'SELECT COUNT(DISTINCT watch_id) FROM watch_run WHERE created_at >= :since',
        $params,
        $types,
    );
    $latencyRows = $connection->fetchAllAssociative(
        "SELECT r.started_at, a.delivered_at FROM watch_alert a INNER JOIN watch_signal s ON s.id = a.signal_id INNER JOIN watch_run r ON r.id = s.run_id WHERE a.created_at >= :since AND s.severity = 'critical' AND r.started_at IS NOT NULL AND a.delivered_at IS NOT NULL",
        $params,
        $types,
    );
    $latencies = [];
    foreach ($latencyRows as $row) {
        $started = new DateTimeImmutable((string) $row['started_at']);
        $delivered = new DateTimeImmutable((string) $row['delivered_at']);
        $latencies[] = max(0, $delivered->getTimestamp() - $started->getTimestamp());
    }
    $p95 = watchPercentile95($latencies);

    $duplicateGroups = (int) $connection->fetchOne(
        'SELECT COUNT(*) FROM (SELECT watch_id, semantic_key FROM watch_alert WHERE created_at >= :since GROUP BY watch_id, semantic_key HAVING COUNT(*) > 1) duplicated_alerts',
        $params,
        $types,
    );
    $missingImmediateAlerts = (int) $connection->fetchOne(
        "SELECT COUNT(*) FROM watch_signal s LEFT JOIN watch_alert a ON a.signal_id = s.id WHERE s.created_at >= :since AND s.disposition = 'immediate' AND a.id IS NULL",
        $params,
        $types,
    );
    $unsafeCriticalSignals = (int) $connection->fetchOne(
        "SELECT COUNT(*) FROM watch_signal WHERE created_at >= :since AND severity = 'critical' AND confidence >= 0.85 AND novelty >= 0.70 AND corroboration_count < 2 AND primary_official = 0 AND disposition <> 'review'",
        $params,
        $types,
    );
    $failedDeliveries = (int) $connection->fetchOne(
        "SELECT COUNT(*) FROM watch_alert WHERE created_at >= :since AND status = 'failed'",
        $params,
        $types,
    );

    $diagnostics = $diagnosticsService->summary($now);
    $healthyWorker = false;
    foreach ($diagnostics['workers'] ?? [] as $worker) {
        if (($worker['health'] ?? null) === 'healthy') {
            $healthyWorker = true;
            break;
        }
    }

    $durationHours = round(($now->getTimestamp() - $startedAt->getTimestamp()) / 3600, 2);
    $gates = [
        'duration_72h' => $durationHours >= 72.0,
        'representative_watches' => $watchCount >= $expectedWatches,
        'critical_alert_p95_under_300s' => $p95 !== null && $p95 < 300.0,
        'no_semantic_duplicates' => $duplicateGroups === 0,
        'no_immediate_signal_without_alert' => $missingImmediateAlerts === 0,
        'uncorroborated_critical_signals_stay_in_review' => $unsafeCriticalSignals === 0,
        'no_failed_alert_delivery' => $failedDeliveries === 0,
        'worker_healthy_at_report_time' => $healthyWorker,
    ];

    return [
        'object' => 'watch_pilot_report',
        'generated_at' => $now->format(DATE_ATOM),
        'started_at' => $startedAt->format(DATE_ATOM),
        'duration_hours' => $durationHours,
        'expected_watch_count' => $expectedWatches,
        'observed_watch_count' => $watchCount,
        'runs' => watchPilotGroupedCounts($connection, 'watch_run', 'status', $startedAt),
        'signals' => watchPilotGroupedCounts($connection, 'watch_signal', 'disposition', $startedAt),
        'alerts' => watchPilotGroupedCounts($connection, 'watch_alert', 'status', $startedAt),
        'alert_latency_seconds' => [
            'sample_count' => count($latencies),
            'p95' => $p95,
            'target' => 300,
        ],
        'provider_usage' => $runs->usageSince($startedAt),
        'anomalies' => [
            'semantic_duplicate_groups' => $duplicateGroups,
            'immediate_signals_without_alert' => $missingImmediateAlerts,
            'unsafe_critical_signals' => $unsafeCriticalSignals,
            'failed_alert_deliveries' => $failedDeliveries,
        ],
        'gates' => $gates,
        'conformant' => !in_array(false, $gates, true),
    ];
}

function watchPilotMain(array $arguments): int
{
    $startedAt = null;
    $expectedWatches = 20;
    $output = null;
    $final = in_array('--final', $arguments, true);
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--started-at=')) {
            $startedAt = new DateTimeImmutable(substr($argument, 13));
        } elseif (preg_match('/^--expected-watches=(\d+)$/', $argument, $matches)) {
            $expectedWatches = max(1, (int) $matches[1]);
        } elseif (str_starts_with($argument, '--output=')) {
            $output = substr($argument, 9);
        }
    }
    if (!$startedAt instanceof DateTimeImmutable) {
        fwrite(STDERR, "Usage: php ops/staging/watch-pilot-report.php --started-at=ISO-8601 [--expected-watches=20] [--output=file.json] [--final]\n");
        return 2;
    }

    try {
        $root = dirname(__DIR__, 2);
        /** @var Psr\Container\ContainerInterface $container */
        $container = require $root . '/bootstrap/app.php';
        $report = watchPilotReport($container, $startedAt, $expectedWatches);
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        if (is_string($output) && $output !== '') {
            $directory = dirname($output);
            if (!is_dir($directory) || !is_writable($directory)) {
                throw new RuntimeException('Pilot report output directory is not writable.');
            }
            file_put_contents($output, $json, LOCK_EX);
        }
        echo $json;
        return $final && !$report['conformant'] ? 1 : 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Watch pilot report failed: ' . $error->getMessage() . PHP_EOL);
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(watchPilotMain($argv));
}
