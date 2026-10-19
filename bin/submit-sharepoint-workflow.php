<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/autoload.php';
if (PHP_SAPI !== 'cli' || count($argv) !== 5) { exit(2); }
try {
    (new Microsoft\Infrastructure\Temporal\SharePointImportWorkflowLauncher())
        ->submitDirect($argv[1], $argv[2], $argv[3], $argv[4]);
} catch (Throwable) {
    exit(1);
}