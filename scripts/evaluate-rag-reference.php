<?php

declare(strict_types=1);

use Rag\Application\Tevv\RagReferenceEvaluator;

require dirname(__DIR__) . '/bootstrap/autoload.php';

$path = $argv[1] ?? dirname(__DIR__) . '/tests/Fixtures/rag/reference-set.json';
$payload = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$cases = is_array($payload['cases'] ?? null) ? $payload['cases'] : [];
$result = (new RagReferenceEvaluator())->evaluate($cases);
fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
