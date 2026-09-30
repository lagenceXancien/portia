<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Easy\Container\Container;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Config\ConfigResolver;
use Shared\Infrastructure\Config\EnvironmentBoolean;
use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Config\ProviderWebhookConfigurationGuard;
use Shared\Infrastructure\Config\ProviderRemoteAssetConfigurationGuard;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;
use Shared\Infrastructure\Config\ProductionDatabaseGuard;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;

$rootDir = dirname(__DIR__);

// Load environment variables.
$dotenv = Dotenv::createImmutable(
    $rootDir,
    ['.env', '.env.example']
)->safeLoad();

$environment = (string) env('ENVIRONMENT', 'install');
$enableDebugging = EnvironmentBoolean::read('DEBUG');
$enableCaching = EnvironmentBoolean::read('CACHE');
$providerWebhooksEnabled = EnvironmentBoolean::read(
    'SECURITY_PROVIDER_WEBHOOKS_ENABLED',
);
$providerRemoteAssetsEnabled = EnvironmentBoolean::read(
    'SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED',
);
$lumaSweeperEnabled = EnvironmentBoolean::read(
    'SECURITY_LUMA_TEMP_INPUT_SWEEPER_ENABLED',
);
$modelRegistryLegacyReadEnabled = EnvironmentBoolean::read(
    'MODEL_REGISTRY_LEGACY_READ_ENABLED',
);
$optionSecretLegacyReadEnabled = EnvironmentBoolean::read(
    'OPTION_SECRET_LEGACY_READ_ENABLED',
);

ProviderWebhookConfigurationGuard::assertSafe($providerWebhooksEnabled);
ProviderRemoteAssetConfigurationGuard::assertSafe(
    $providerRemoteAssetsEnabled,
    $lumaSweeperEnabled
);

ProductionConfigurationGuard::assertSafe(
    $environment,
    $enableDebugging,
    $enableCaching,
    (string) env('JWT_TOKEN', ''),
    (string) env('AUDIT_LOG_HMAC_KEYS', '{}'),
    (int) env('AUDIT_LOG_HMAC_CURRENT_VERSION', 0)
);
(new ModelRegistryStorageGuard())->assertSafe(
    $rootDir,
    $environment,
    $modelRegistryLegacyReadEnabled,
);

// Production runs on MySQL; SQLite needs a dated and approved exception,
// traced once a day (US-056).
$databaseGuard = new ProductionDatabaseGuard();
$today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$sqliteException = $databaseGuard->assertSafe(
    $environment,
    (string) env('DB_DRIVER', ''),
    (string) env('PRODUCTION_SQLITE_EXCEPTION', ''),
    $today,
);
if ($sqliteException !== null) {
    $databaseGuard->trace($sqliteException, $rootDir . '/var/log', $today);
}

// Load configuration.
$config = new Config();

$webroot = $rootDir . "/" . trim(isset($_ENV['PUBLIC_DIR']) ? $_ENV['PUBLIC_DIR'] : 'public', '/');
$config->set('dirs', [
    'root' => $rootDir,
    'webroot' => $webroot,
    'cache' => $rootDir . '/var/cache',
    'log' => $rootDir . '/var/log/',
    'src' => $rootDir . '/src',
    'views' => $rootDir . '/resources/views',
    'uploads' => $webroot . '/uploads',
    'private' => $rootDir . '/var/private',
    'private_uploads' => $rootDir . '/var/private/uploads',
    'private_embeddings' => $rootDir . '/var/private/embeddings',
    'locale' => $rootDir . '/locale',
    'extensions' => $rootDir . '/extra/extensions',
    'artifacts' => $rootDir . '/extra/artifacts',
]);
$config->set('environment', $environment);
$config->set("enable_debugging", $enableDebugging);
$config->set('enable_caching', $enableCaching);
$config->set('security', [
    // Critical integration surfaces remain fail-closed until their dedicated
    // remediation and deployment checks have been completed.
    'provider_remote_assets_enabled' => $providerRemoteAssetsEnabled,
    'luma_temp_input_sweeper_enabled' => $lumaSweeperEnabled,
    'luma_temp_input_sweeper_max_staleness' => (int) env(
        'SECURITY_LUMA_TEMP_INPUT_SWEEPER_MAX_STALENESS',
        7_200
    ),
    'provider_webhooks_enabled' => $providerWebhooksEnabled,
    'provider_metadata_writes_enabled' => EnvironmentBoolean::read(
        'SECURITY_PROVIDER_METADATA_WRITES_ENABLED'
    ),
    'offline_payments_enabled' => EnvironmentBoolean::read(
        'SECURITY_OFFLINE_PAYMENTS_ENABLED'
    ),
    // Derive a purpose-specific, non-reversible key. Raw identifiers are
    // never persisted by the application-level rate limiter.
    'rate_limit_hmac_key' => hash_hmac(
        'sha256',
        'avatawork-rate-limit-v1',
        (string) env('JWT_TOKEN', 'development-rate-limit-key')
    ),
    'csrf_cookie_name' => (string) env('COOKIE_PREFIX', '') . 'csrf',
    'byok_kek_provider_class' => str_replace(
        '\\\\',
        '\\',
        getenv('BYOK_KEK_PROVIDER_CLASS')
        ?: EnvironmentKeyEncryptionKeyProvider::class
    ),
    'byok_kek_keyring' => (string) env('BYOK_KEK_KEYRING', '{}'),
    'byok_kek_current_version' => (int) env(
        'BYOK_KEK_CURRENT_VERSION',
        0
    ),
    // Plaintext dual-read exists only for the bounded production migration.
    // It is disabled before and immediately after that maintenance window.
    'byok_legacy_read_enabled' => EnvironmentBoolean::read(
        'BYOK_LEGACY_READ_ENABLED'
    ),
    'model_registry_legacy_read_enabled' => $modelRegistryLegacyReadEnabled
        ? 'enabled'
        : 'disabled',
    'option_secret_legacy_read_enabled' => $optionSecretLegacyReadEnabled,
]);

// Where user files are stored: local disk, or a private S3-compatible bucket
// (US-071). An unusable configuration stops the startup.
$storage = [
    'driver' => strtolower(trim((string) env('STORAGE_DRIVER', 'local'))),
    // Adapter every new file must go to; null leaves the choice to the
    // administration setting (local disk or an adapter brought by a plugin).
    'cdn_adapter' => strtolower(trim((string) env('STORAGE_DRIVER', 'local'))) === 's3' ? 's3' : null,
    's3' => [
        'bucket' => (string) env('S3_BUCKET', ''),
        'region' => (string) env('S3_REGION', ''),
        'endpoint' => (string) env('S3_ENDPOINT', ''),
        'public_endpoint' => (string) env('S3_PUBLIC_ENDPOINT', ''),
        'access_key_id' => (string) env('S3_ACCESS_KEY_ID', ''),
        'secret_access_key' => (string) env('S3_SECRET_ACCESS_KEY', ''),
        'path_style' => EnvironmentBoolean::read('S3_USE_PATH_STYLE_ENDPOINT'),
        'server_side_encryption' => (string) env('S3_SERVER_SIDE_ENCRYPTION', ''),
        'signed_url_ttl' => (int) env('S3_SIGNED_URL_TTL', 300),
        'insecure_endpoint_allowed' => EnvironmentBoolean::read('S3_INSECURE_ENDPOINT_ALLOWED'),
    ],
    // Purpose-specific key: a signed file URL cannot be replayed elsewhere.
    'url_signing_key' => hash_hmac(
        'sha256',
        'avatawork-stored-file-url-v1',
        (string) env('JWT_TOKEN', 'development-stored-file-url-key')
    ),
];
(new ObjectStorageConfiguration($storage))->assertUsable($environment);
$config->set('storage', $storage);

// Off-site copy of the backups (US-081): a bucket distinct from the one of the
// application. The variables are given to the backup command only, never to
// the running application.
$config->set('backup', [
    'driver' => (string) env('BACKUP_S3_BUCKET', '') === '' ? 'local' : 's3',
    's3' => [
        'bucket' => (string) env('BACKUP_S3_BUCKET', ''),
        'region' => (string) env('BACKUP_S3_REGION', ''),
        'endpoint' => (string) env('BACKUP_S3_ENDPOINT', ''),
        'access_key_id' => (string) env('BACKUP_S3_ACCESS_KEY_ID', ''),
        'secret_access_key' => (string) env('BACKUP_S3_SECRET_ACCESS_KEY', ''),
        'path_style' => EnvironmentBoolean::read('BACKUP_S3_USE_PATH_STYLE_ENDPOINT'),
        'server_side_encryption' => (string) env('BACKUP_S3_SERVER_SIDE_ENCRYPTION', ''),
        'insecure_endpoint_allowed' => EnvironmentBoolean::read('BACKUP_S3_INSECURE_ENDPOINT_ALLOWED'),
    ],
]);

$lc = json_decode(file_get_contents($rootDir . '/locale/locale.json'), true);
$config->set('locale', $lc);

// Setup container.
$container = new Container();

$container->pushResolver(new ConfigResolver($config));
$container->set(Config::class, $config);

$container->set('bootstrappers', require 'config/bootstrappers.php');
$container->set('commands', require 'config/commands.php');
$container->set('migrations', require 'config/migrations.php');
$container->set('providers', require 'config/providers.php');

// Get version
$version = file_exists($rootDir . '/VERSION')
    ? file_get_contents($rootDir . '/VERSION')
    : 'dev';
$container->set('version', $version ? trim($version) : 'dev');

// BUILD_SHA is supplied by the immutable release artifact. Never reflect an
// arbitrary environment value from the public version endpoint.
$buildSha = strtolower(trim((string) env('BUILD_SHA', '')));
$container->set(
    'build.sha',
    preg_match('/\A[0-9a-f]{40,64}\z/', $buildSha) === 1
    ? $buildSha
    : 'unknown'
);

return $container;
