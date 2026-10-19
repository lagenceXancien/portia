<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Backup;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

/** SQLite + private-storage bundle. Run only after pausing writers and draining operations. */
final class MissionBackupBundle
{
    public function create(string $database, PrivateStorageInterface $storage, string $destination, bool $writersPaused): array
    {
        if (!$writersPaused || !is_file($database)) { throw new \RuntimeException('backup_requires_quiesced_database'); }
        $entries = iterator_to_array($storage->listContents('', true));
        $this->newDirectory($destination);
        $db = new \PDO('sqlite:' . $database); $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('VACUUM INTO ' . $db->quote($destination . '/database.sqlite'));
        $copy = new \PDO('sqlite:' . $destination . '/database.sqlite');
        if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') { throw new \RuntimeException('backup_database_invalid'); }
        $manifest = ['format' => 'avatawork-sqlite-private-v1', 'created_at' => gmdate(DATE_ATOM),
            'database_sha256' => hash_file('sha256', $destination . '/database.sqlite'), 'files' => []];
        foreach ($entries as $entry) {
            if (!$entry->isFile()) { continue; }
            $path = $this->safePath($entry->path()); $target = $destination . '/private/' . $path;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) { throw new \RuntimeException('backup_directory_unavailable'); }
            $input = $storage->readStream($path); $output = fopen($target, 'xb');
            if ($output === false) { fclose($input); throw new \RuntimeException('backup_file_unavailable'); }
            try { if (stream_copy_to_stream($input, $output) === false) { throw new \RuntimeException('backup_copy_failed'); } }
            finally { fclose($input); fclose($output); }
            $manifest['files'][] = ['path' => $path, 'size' => filesize($target), 'sha256' => hash_file('sha256', $target)];
        }
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($destination . '/manifest.json', $json) !== strlen($json)) { throw new \RuntimeException('backup_manifest_write_failed'); }
        return $manifest;
    }
    /** Build the same private-file snapshot around a transactional MySQL dump. */
    public function createSqlDump(string $dump, PrivateStorageInterface $storage, string $destination, bool $writersPaused, string $driver = 'mysql'): array
    {
        if (!$writersPaused || $driver !== 'mysql' || !is_file($dump) || filesize($dump) < 1) { throw new \RuntimeException('backup_requires_quiesced_database'); }
        $this->newDirectory($destination);
        if (!copy($dump, $destination . '/database.sql')) { throw new \RuntimeException('backup_database_copy_failed'); }
        $manifest = ['format' => 'avatawork-mysql-private-v1', 'created_at' => gmdate(DATE_ATOM), 'database_file' => 'database.sql',
            'database_sha256' => hash_file('sha256', $destination . '/database.sql'), 'files' => []];
        $this->copyPrivate($storage, $destination, $manifest);
        $this->writeManifest($destination, $manifest);
        return $manifest;
    }
    public function verify(string $bundle): array
    {
        $this->containedFile($bundle, 'manifest.json');
        $manifest = json_decode(file_get_contents($bundle . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $databaseFile = match ($manifest['format'] ?? '') { 'avatawork-sqlite-private-v1' => 'database.sqlite', 'avatawork-mysql-private-v1' => 'database.sql', default => throw new \RuntimeException('backup_database_checksum_mismatch') };
        $this->containedFile($bundle, $databaseFile);
        if (($manifest['database_file'] ?? $databaseFile) !== $databaseFile || !hash_equals($manifest['database_sha256'] ?? '', hash_file('sha256', $bundle . '/' . $databaseFile))) { throw new \RuntimeException('backup_database_checksum_mismatch'); }
        $seen = [];
        foreach ($manifest['files'] as $file) {
            $path = $this->safePath($file['path']);
            if (isset($seen[$path])) { throw new \RuntimeException('backup_duplicate_path'); } $seen[$path] = true;
            $absolute = $bundle . '/private/' . $path;
            $this->containedFile($bundle, 'private/' . $path);
            if (!is_file($absolute) || is_link($absolute) || filesize($absolute) !== $file['size'] || !hash_equals($file['sha256'], hash_file('sha256', $absolute))) { throw new \RuntimeException('backup_file_checksum_mismatch'); }
        }
        return $manifest;
    }
    public function restore(string $bundle, string $destination): array
    {
        $manifest = $this->verify($bundle);
        $this->newDirectory($destination);
        $databaseFile = ($manifest['format'] ?? '') === 'avatawork-mysql-private-v1' ? 'database.sql' : 'database.sqlite';
        if (!copy($bundle . '/' . $databaseFile, $destination . '/' . $databaseFile)) { throw new \RuntimeException('restore_database_failed'); }
        foreach ($manifest['files'] as $file) {
            $path = $this->safePath($file['path']); $target = $destination . '/private/' . $path;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) { throw new \RuntimeException('restore_directory_unavailable'); }
            if (!copy($bundle . '/private/' . $path, $target) || !hash_equals($file['sha256'], hash_file('sha256', $target))) { throw new \RuntimeException('restore_file_failed'); }
        }
        if ($databaseFile === 'database.sqlite') {
            $db = new \PDO('sqlite:' . $destination . '/database.sqlite');
            if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') { throw new \RuntimeException('restore_database_invalid'); }
        }
        return ['files_restored' => count($manifest['files']), 'database_file' => $databaseFile,
            'database_sha256' => hash_file('sha256', $destination . '/' . $databaseFile)];
    }
    private function copyPrivate(PrivateStorageInterface $storage, string $destination, array &$manifest): void
    {
        foreach ($storage->listContents('', true) as $entry) {
            if (!$entry->isFile()) { continue; }
            $path = $this->safePath($entry->path()); $target = $destination . '/private/' . $path;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) { throw new \RuntimeException('backup_directory_unavailable'); }
            $input = $storage->readStream($path); $output = fopen($target, 'xb');
            if ($output === false) { fclose($input); throw new \RuntimeException('backup_file_unavailable'); }
            try { if (stream_copy_to_stream($input, $output) === false) { throw new \RuntimeException('backup_copy_failed'); } }
            finally { fclose($input); fclose($output); }
            $manifest['files'][] = ['path' => $path, 'size' => filesize($target), 'sha256' => hash_file('sha256', $target)];
        }
    }
    private function writeManifest(string $destination, array $manifest): void
    {
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($destination . '/manifest.json', $json) !== strlen($json)) { throw new \RuntimeException('backup_manifest_write_failed'); }
    }
    private function newDirectory(string $path): void
    {
        if (file_exists($path) || is_link($path) || !mkdir($path, 0700, true)) { throw new \RuntimeException('backup_destination_must_be_new'); }
    }
    private function safePath(string $path): string
    {
        if ($path === '' || preg_match('/[\\\\:\x00]/', $path) || str_starts_with($path, '/') || array_intersect(explode('/', $path), ['..', '.', ''])) { throw new \RuntimeException('backup_invalid_path'); }
        return $path;
    }
    private function containedFile(string $bundle, string $relative): void
    {
        $root = realpath($bundle); $file = realpath($bundle . '/' . $relative);
        if ($root === false || $file === false || !is_file($file)) { throw new \RuntimeException('backup_file_unavailable'); }
        $root = str_replace('\\', '/', $root); $file = str_replace('\\', '/', $file);
        if (PHP_OS_FAMILY === 'Windows') { $root = strtolower($root); $file = strtolower($file); }
        if (!str_starts_with($file, rtrim($root, '/') . '/')) { throw new \RuntimeException('backup_file_outside_bundle'); }
    }
}
