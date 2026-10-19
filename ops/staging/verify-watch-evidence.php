<?php

declare(strict_types=1);

use Watch\Domain\Services\EvidenceStorageInterface;

if (!in_array('--execute', $argv, true)) {
    fwrite(STDERR, "Refusing to write staging evidence without --execute.\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
/** @var Psr\Container\ContainerInterface $container */
$container = require $root . '/bootstrap/app.php';
/** @var EvidenceStorageInterface $storage */
$storage = $container->get(EvidenceStorageInterface::class);
$key = sprintf('staging-smoke/%s-%s.txt', gmdate('YmdHis'), bin2hex(random_bytes(8)));
$payload = hash('sha256', random_bytes(32));

try {
    $storage->put($key, $payload, ['purpose' => 'staging-smoke']);
    if (!$storage->exists($key) || !hash_equals($payload, $storage->read($key))) {
        throw new RuntimeException('Evidence write/read verification failed.');
    }
} finally {
    $storage->delete($key);
}

if ($storage->exists($key)) {
    throw new RuntimeException('Evidence cleanup verification failed.');
}

echo "Private evidence storage write/read/delete smoke passed.\n";
