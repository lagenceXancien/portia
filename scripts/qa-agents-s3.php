<?php
declare(strict_types=1);
if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_S3') !== '1') { throw new RuntimeException('isolated_s3_only'); }
$applicationRoot = dirname(__DIR__); chdir($applicationRoot); require $applicationRoot . '/bootstrap/autoload.php';
$endpoint = (string) getenv('PRIVATE_STORAGE_S3_ENDPOINT');
$host = parse_url($endpoint, PHP_URL_HOST);
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || !str_starts_with($endpoint, 'http://')) { throw new RuntimeException('loopback_s3_only'); }
$bucket = (string) getenv('PRIVATE_STORAGE_S3_BUCKET');
if (!str_starts_with($bucket, 'avatawork-test-')) { throw new RuntimeException('disposable_bucket_only'); }
$options = ['version' => 'latest', 'region' => (string) getenv('PRIVATE_STORAGE_S3_REGION'), 'endpoint' => $endpoint,
    'use_path_style_endpoint' => true, 'credentials' => ['key' => getenv('AWS_ACCESS_KEY_ID'), 'secret' => getenv('AWS_SECRET_ACCESS_KEY')]];
$client = new \Aws\S3\S3Client($options);
$mode = $argv[1] ?? '';
if ($mode === 'setup') {
    $client->createBucket(['Bucket' => $bucket]);
    $storage = new \Shared\Infrastructure\FileSystem\PrivateStorage(new \League\Flysystem\AwsS3V3\AwsS3V3Adapter($client, $bucket), ['visibility' => 'private']);
    $storage->write('qualification/smoke.txt', 's3-adapter-proof');
    if ($storage->read('qualification/smoke.txt') !== 's3-adapter-proof') { throw new RuntimeException('s3_read_mismatch'); }
    $storage->delete('qualification/smoke.txt');
    if ($storage->fileExists('qualification/smoke.txt')) { throw new RuntimeException('s3_delete_failed'); }
    echo "S3 adapter write/read/delete passed.\n"; exit(0);
}
if ($mode !== 'verify') { throw new RuntimeException('Specify setup or verify.'); }
$storage = new \Shared\Infrastructure\FileSystem\PrivateStorage(new \League\Flysystem\AwsS3V3\AwsS3V3Adapter($client, $bucket), ['visibility' => 'private']);
$files = array_values(array_filter(iterator_to_array($storage->listContents('', true)), fn ($entry) => $entry->isFile()));
if ($files === []) { throw new RuntimeException('authenticated_s3_files_missing'); }
$root = sys_get_temp_dir() . '/avatawork-s3-backup-' . bin2hex(random_bytes(8)); mkdir($root, 0700, true);
try {
    file_put_contents($root . '/database.sql', "-- isolated S3 backup proof\nSELECT 1;\n");
    $service = new \AgentWork\Infrastructure\Backup\MissionBackupBundle();
    $manifest = $service->createSqlDump($root . '/database.sql', $storage, $root . '/bundle', true);
    $service->restore($root . '/bundle', $root . '/restored');
    if (count($manifest['files']) !== count($files)) { throw new RuntimeException('s3_backup_inventory_mismatch'); }
    foreach ($manifest['files'] as $file) {
        $bytes = file_get_contents($root . '/restored/private/' . $file['path']);
        if (!hash_equals($file['sha256'], hash('sha256', $bytes))) { throw new RuntimeException('s3_restore_checksum_mismatch'); }
        $key = 'qualification/restored/' . hash('sha256', $file['path']); $storage->write($key, $bytes);
        if (!hash_equals($file['sha256'], hash('sha256', $storage->read($key)))) { throw new RuntimeException('s3_reupload_checksum_mismatch'); }
        $storage->delete($key);
    }
    echo 'Authenticated S3 files, backup, restore and checksums passed: ' . count($files) . " objects.\n";
} finally { (new \Symfony\Component\Filesystem\Filesystem())->remove($root); }
