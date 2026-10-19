<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/autoload.php';
if (PHP_SAPI !== 'cli' || count($argv) !== 6) { exit(2); }
try {
    (new AgentWork\Infrastructure\Temporal\MissionWorkflowLauncher())
        ->submitDirect($argv[1], (int) $argv[2], $argv[3], $argv[4], $argv[5]);
    // Read by the launcher: PHP may crash on exit on Windows (grpc) after this point.
    echo "submitted\n";
    flush();
} catch (Throwable) {
    exit(1);
}
