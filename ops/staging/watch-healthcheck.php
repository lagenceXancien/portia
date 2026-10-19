<?php

declare(strict_types=1);

function watchHealthcheckUrl(?string $address = null): string
{
    $address = trim($address ?? (string) getenv('TEMPORAL_STATUS_ADDRESS')) ?: '127.0.0.1:2114';
    if (!preg_match('/^(127\.0\.0\.1|localhost|\[::1\]):([1-9][0-9]{0,4})$/i', $address, $matches)) {
        throw new RuntimeException('Temporal status address must be a loopback host and valid port.');
    }
    if ((int) $matches[2] > 65535) {
        throw new RuntimeException('Temporal status port is out of range.');
    }

    return 'http://' . $address . '/health?plugin=temporal';
}

function watchHealthcheckMain(array $arguments): int
{
    $timeout = 10;
    foreach ($arguments as $argument) {
        if (preg_match('/^--timeout=(\d+)$/', $argument, $matches)) {
            $timeout = max(1, min(60, (int) $matches[1]));
        }
    }

    try {
        $url = watchHealthcheckUrl();
        $deadline = microtime(true) + $timeout;
        do {
            $context = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $context);
            $statusLine = $http_response_header[0] ?? '';
            if ($body !== false && preg_match('#\s2\d\d\s#', $statusLine)) {
                echo "Temporal worker healthcheck passed.\n";
                return 0;
            }
            usleep(250000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Temporal RoadRunner health endpoint did not become ready.');
    } catch (Throwable $error) {
        fwrite(STDERR, 'Watch worker healthcheck failed: ' . $error->getMessage() . PHP_EOL);
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(watchHealthcheckMain($argv));
}
