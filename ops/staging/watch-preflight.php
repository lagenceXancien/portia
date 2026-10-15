<?php

declare(strict_types=1);

use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Symfony\Component\Yaml\Yaml;

const WATCH_PREFLIGHT_ROOT = __DIR__ . '/../..';

/** @return list<string> */
function watchArtifactPreflight(): array
{
    require_once WATCH_PREFLIGHT_ROOT . '/vendor/autoload.php';

    $checks = [];
    foreach ([
        'config/temporal/rr.staging.yaml',
        'ops/systemd/avatawork-watch-worker.service',
        'ops/staging/watch-worker.env.example',
        'scripts/verify-watch-operations.php',
    ] as $path) {
        if (!is_file(WATCH_PREFLIGHT_ROOT . '/' . $path)) {
            throw new RuntimeException('Missing staging artifact: ' . $path);
        }
        $checks[] = 'file:' . $path;
    }

    if (!class_exists(AwsS3V3Adapter::class)) {
        throw new RuntimeException('The Flysystem S3 adapter is not installed.');
    }
    $checks[] = 'dependency:flysystem-s3';

    $rr = Yaml::parseFile(WATCH_PREFLIGHT_ROOT . '/config/temporal/rr.staging.yaml');
    if (!is_array($rr) || ($rr['version'] ?? null) !== '3') {
        throw new RuntimeException('RoadRunner staging configuration must use schema version 3.');
    }
    foreach (['key', 'cert', 'server_name'] as $field) {
        if (empty($rr['temporal']['tls'][$field])) {
            throw new RuntimeException('RoadRunner staging TLS field is missing: ' . $field);
        }
    }
    if (($rr['status']['address'] ?? null) !== '${TEMPORAL_STATUS_ADDRESS:-127.0.0.1:2114}') {
        throw new RuntimeException('RoadRunner status endpoint must default to loopback.');
    }
    $checks[] = 'temporal:mtls-configured';
    $checks[] = 'status:loopback';

    return $checks;
}

/** @return list<string> */
function watchRuntimePreflight(): array
{
    $checks = watchArtifactPreflight();

    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException('PHP 8.2 or newer is required.');
    }
    foreach (['json', 'openssl', 'pdo', 'sockets', 'sodium'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('Required PHP extension is missing: ' . $extension);
        }
    }
    $checks[] = 'platform:php-8.2';
    $checks[] = 'platform:extensions';

    watchExpectValue('ENVIRONMENT', 'prod');
    watchExpectBoolean('DEBUG', false);
    watchExpectBoolean('CACHE', true);
    watchExpectValue('WATCH_ORCHESTRATOR', 'temporal');
    watchExpectValue('WATCH_EVIDENCE_STORAGE', 's3');
    watchExpectBoolean('WATCH_TEMPORAL_TEST_MODE', false, true);
    $checks[] = 'runtime:production-guards';

    $commit = watchRequiredEnvironment('WATCH_DEPLOYMENT_COMMIT');
    if (!preg_match('/^[a-f0-9]{40}$/', $commit)) {
        throw new RuntimeException('WATCH_DEPLOYMENT_COMMIT must be the full 40-character Git commit.');
    }
    $checks[] = 'release:identified-commit';

    foreach (['TEMPORAL_ADDRESS', 'TEMPORAL_NAMESPACE', 'TEMPORAL_TASK_QUEUE', 'TEMPORAL_TLS_SERVER_NAME'] as $name) {
        watchRequiredEnvironment($name);
    }
    if (getenv('TEMPORAL_TASK_QUEUE') !== 'avatawork-watch-v1') {
        throw new RuntimeException('TEMPORAL_TASK_QUEUE must remain avatawork-watch-v1 for workflow V1.');
    }
    foreach (['TEMPORAL_TLS_CERT_PATH', 'TEMPORAL_TLS_KEY_PATH'] as $name) {
        watchRequireReadableSecretFile($name, $name === 'TEMPORAL_TLS_KEY_PATH');
    }
    $ca = trim((string) getenv('TEMPORAL_TLS_CA_PATH'));
    if ($ca !== '' && !is_readable($ca)) {
        throw new RuntimeException('TEMPORAL_TLS_CA_PATH is not readable.');
    }
    watchRequireLoopbackAddress('TEMPORAL_STATUS_ADDRESS');
    $checks[] = 'temporal:cloud-ready';

    foreach (['WATCH_S3_BUCKET', 'WATCH_S3_REGION', 'WATCH_S3_PREFIX'] as $name) {
        watchRequiredEnvironment($name);
    }
    watchExpectBoolean('WATCH_S3_ALLOW_INSECURE_ENDPOINT', false, true);
    $endpoint = trim((string) getenv('WATCH_S3_ENDPOINT'));
    if ($endpoint !== '' && strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException('WATCH_S3_ENDPOINT must use HTTPS in staging.');
    }
    $iamRole = watchBooleanEnvironment('WATCH_S3_USE_IAM_ROLE', false);
    $accessKey = trim((string) getenv('WATCH_S3_ACCESS_KEY_ID'));
    $secretKey = trim((string) getenv('WATCH_S3_SECRET_ACCESS_KEY'));
    if (($accessKey === '') !== ($secretKey === '')) {
        throw new RuntimeException('S3 access key and secret must be configured together.');
    }
    if (!$iamRole && $accessKey === '') {
        throw new RuntimeException('S3 requires an explicit IAM role or dedicated credentials.');
    }
    $sse = trim((string) getenv('WATCH_S3_SSE')) ?: 'AES256';
    if (!in_array($sse, ['AES256', 'aws:kms'], true)) {
        throw new RuntimeException('WATCH_S3_SSE must be AES256 or aws:kms.');
    }
    if ($sse === 'aws:kms') {
        watchRequiredEnvironment('WATCH_S3_KMS_KEY_ID');
    }
    $checks[] = 'evidence:s3-private-encrypted';

    watchRequireHttpsOptional('WATCH_OTEL_ENDPOINT');
    $langfuseEndpoint = trim((string) getenv('WATCH_LANGFUSE_OTEL_ENDPOINT'));
    $langfusePublic = trim((string) getenv('LANGFUSE_PUBLIC_KEY'));
    $langfuseSecret = trim((string) getenv('LANGFUSE_SECRET_KEY'));
    $langfuseValues = [$langfuseEndpoint !== '', $langfusePublic !== '', $langfuseSecret !== ''];
    if (count(array_unique($langfuseValues)) !== 1) {
        throw new RuntimeException('Private Langfuse endpoint and both keys must be configured together.');
    }
    watchRequireHttpsOptional('WATCH_LANGFUSE_OTEL_ENDPOINT');
    $checks[] = 'telemetry:secret-pairs';

    return $checks;
}

function watchRequiredEnvironment(string $name): string
{
    $value = trim((string) getenv($name));
    if ($value === '') {
        throw new RuntimeException('Required staging variable is missing: ' . $name);
    }

    return $value;
}

function watchExpectValue(string $name, string $expected): void
{
    if (strtolower(trim((string) getenv($name))) !== strtolower($expected)) {
        throw new RuntimeException($name . ' must be ' . $expected . ' in staging.');
    }
}

function watchExpectBoolean(string $name, bool $expected, bool $allowMissing = false): void
{
    $raw = getenv($name);
    if ($allowMissing && ($raw === false || trim((string) $raw) === '')) {
        return;
    }
    if (watchBooleanEnvironment($name, !$expected) !== $expected) {
        throw new RuntimeException($name . ' has an unsafe staging value.');
    }
}

function watchBooleanEnvironment(string $name, bool $default): bool
{
    $raw = getenv($name);
    if ($raw === false || trim((string) $raw) === '') {
        return $default;
    }
    $value = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    if ($value === null) {
        throw new RuntimeException($name . ' must be true or false.');
    }

    return $value;
}

function watchRequireReadableSecretFile(string $name, bool $privateKey): void
{
    $path = watchRequiredEnvironment($name);
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException($name . ' is not a readable file.');
    }
    if ($privateKey && DIRECTORY_SEPARATOR === '/' && ((fileperms($path) ?: 0) & 0077) !== 0) {
        throw new RuntimeException($name . ' must not be readable by group or other users.');
    }
}

function watchRequireLoopbackAddress(string $name): void
{
    $address = trim((string) getenv($name)) ?: '127.0.0.1:2114';
    $host = str_contains($address, ':') ? substr($address, 0, strrpos($address, ':')) : $address;
    if (!in_array(strtolower(trim($host, '[]')), ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException($name . ' must bind to loopback.');
    }
}

function watchRequireHttpsOptional(string $name): void
{
    $endpoint = trim((string) getenv($name));
    if ($endpoint !== '' && strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
        throw new RuntimeException($name . ' must use HTTPS.');
    }
}

function watchPreflightMain(array $arguments): int
{
    try {
        $checks = in_array('--runtime', $arguments, true) ? watchRuntimePreflight() : watchArtifactPreflight();
        echo json_encode(['status' => 'ready', 'checks' => $checks], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, 'Watch staging preflight failed: ' . $error->getMessage() . PHP_EOL);
        return 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(watchPreflightMain($argv));
}
