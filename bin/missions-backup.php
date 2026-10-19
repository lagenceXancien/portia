<?php
declare(strict_types=1);
$root = dirname(__DIR__); chdir($root); require $root . '/bootstrap/autoload.php';
use AgentWork\Infrastructure\Backup\MissionBackupBundle;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Shared\Infrastructure\FileSystem\PrivateStorage;
$options = getopt('', ['database:', 'sql-dump:', 'private:', 'bundle:', 'restore-to:', 'writers-paused']);
try {
    $bundle = $options['bundle'] ?? '';
    if ($bundle === '') { throw new RuntimeException('Specify --bundle.'); }
    $service = new MissionBackupBundle();
    if (isset($options['restore-to'])) { $result = $service->restore($bundle, $options['restore-to']); }
    else {
        $private = realpath($options['private'] ?? ''); $database = realpath($options['database'] ?? $options['sql-dump'] ?? '');
        if (!$private || !is_dir($private) || !$database || !is_file($database)) { throw new RuntimeException('Specify existing --database or --sql-dump and --private paths.'); }
        $parent = realpath(dirname($bundle));
        if (!$parent || str_starts_with(strtolower(str_replace('\\', '/', $parent) . '/'), strtolower(str_replace('\\', '/', $private) . '/'))) { throw new RuntimeException('The bundle must be outside private storage in an existing parent directory.'); }
        $storage = new PrivateStorage(new LocalFilesystemAdapter($private));
        $manifest = isset($options['sql-dump']) ? $service->createSqlDump($database, $storage, $bundle, isset($options['writers-paused']))
            : $service->create($database, $storage, $bundle, isset($options['writers-paused']));
        $result = ['files_copied' => count($manifest['files']), 'database_sha256' => $manifest['database_sha256']];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(1); }
