<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$container = include $root . '/bootstrap/app.php';
$connection = $container->get(Doctrine\ORM\EntityManagerInterface::class)->getConnection();
$schema = $connection->createSchemaManager();
$references = [];

foreach ($schema->listTables() as $table) {
    $textColumns = [];
    foreach ($table->getColumns() as $column) {
        $type = strtolower($column->getType()::class);
        if (str_contains($type, 'stringtype') || str_contains($type, 'texttype') || str_contains($type, 'jsontype')) {
            $textColumns[] = $column->getName();
        }
    }

    if ($textColumns === []) {
        continue;
    }

    $quotedTable = $connection->quoteIdentifier($table->getName());
    $select = implode(', ', array_map([$connection, 'quoteIdentifier'], $textColumns));

    foreach ($connection->fetchAllAssociative("SELECT {$select} FROM {$quotedTable}") as $row) {
        foreach ($row as $column => $value) {
            if (!is_string($value) || !preg_match('~/(?:uploads|storage|files|media)/~', $value)) {
                continue;
            }

            preg_match_all(
                '~(?:https?://[^\s"\'<>]+)?/(?:uploads|storage|files|media)/[A-Za-z0-9._/-]+~',
                $value,
                $matches
            );
            foreach ($matches[0] ?? [] as $match) {
                $path = parse_url($match, PHP_URL_PATH) ?: $match;
                $references[$path][] = $table->getName() . '.' . $column;
            }
        }
    }
}

ksort($references);
$missing = 0;

foreach ($references as $path => $locations) {
    $exists = is_file($root . '/public' . $path);
    $missing += $exists ? 0 : 1;

    echo sprintf(
        "[%s] %s (%s)%s",
        $exists ? 'OK' : 'MISSING',
        $path,
        implode(', ', array_unique($locations)),
        PHP_EOL
    );
}

echo sprintf(
    "%d local file reference(s), %d missing.%s",
    count($references),
    $missing,
    PHP_EOL
);

exit($missing === 0 ? 0 : 1);
