#!/usr/bin/env php
<?php

/**
 * Vérifie qu'un serveur a tout ce qu'il faut pour faire tourner Avatawork.
 *
 *   php bin/check-server.php
 *
 * Autonome : il ne démarre pas l'application, qui refuse justement de
 * démarrer en production quand un réglage obligatoire manque. Il lit le .env
 * comme elle et réutilise ses propres contrôles. Sortie 1 si un point
 * obligatoire échoue ; les avertissements ne bloquent pas.
 */

declare(strict_types=1);

use Dotenv\Dotenv;
use Shared\Infrastructure\Config\ProductionConfigurationGuard;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Infrastructure\Security\EnvironmentKeyEncryptionKeyProvider;

$root = dirname(__DIR__);
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "✖ vendor/autoload.php absent : lancez composer install --no-dev.\n");
    exit(1);
}
chdir($root); // bootstrap/autoload.php resolves vendor/ from the project root.
require $root . '/bootstrap/autoload.php';

$failures = 0;
$report = function (string $state, string $label, string $hint = '') use (&$failures): void {
    $failures += $state === 'fail' ? 1 : 0;
    $mark = ['ok' => '✔', 'fail' => '✖', 'warn' => '!'][$state];
    echo sprintf("%s %s%s\n", $mark, $label, $hint !== '' ? "\n    → " . $hint : '');
};
$section = fn (string $title) => print("\n" . $title . "\n");

// PHP
$section('PHP');
$report(version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : 'fail', 'PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '8.2.0', '>=') ? '' : 'PHP 8.2 ou plus est requis.');
foreach (['pdo_mysql', 'intl', 'gd', 'bcmath', 'sodium', 'mbstring', 'curl', 'openssl', 'zip', 'fileinfo'] as $extension) {
    $report(extension_loaded($extension) ? 'ok' : 'fail', 'Extension ' . $extension, extension_loaded($extension) ? '' : 'Installez ou activez l’extension PHP ' . $extension . '.');
}

// .env
$section('Fichier .env');
if (!is_file($root . '/.env')) {
    $report('fail', '.env absent', 'Passez par l’installeur (/install) ou copiez .env.example en .env et remplissez-le.');
    exit(1);
}
Dotenv::createImmutable($root, ['.env'])->safeLoad();
$env = static fn (string $name, string $default = ''): string => trim((string) env($name, $default));
$flag = static fn (string $name, bool $default = false): bool => in_array(strtolower($env($name, $default ? 'true' : 'false')), ['1', 'true', 'yes', 'on'], true);

$environment = strtolower($env('ENVIRONMENT', 'install'));
$production = $environment === 'prod';
$known = in_array($environment, ['prod', 'dev', 'demo', 'install'], true);
$report($known ? 'ok' : 'fail', 'ENVIRONMENT=' . $environment, $known ? '' : 'Valeurs possibles : prod, dev, demo, install.');
if ($environment === 'install') {
    $report('warn', 'Installation non terminée', 'Ouvrez /install dans le navigateur pour la finir.');
}

try {
    ProductionConfigurationGuard::assertSafe(
        'prod',
        $flag('DEBUG'),
        $flag('CACHE'),
        $env('JWT_TOKEN'),
        $env('AUDIT_LOG_HMAC_KEYS', '{}'),
        (int) $env('AUDIT_LOG_HMAC_CURRENT_VERSION', '0'),
    );
    $report('ok', 'DEBUG, CACHE, JWT_TOKEN et clés du journal d’audit prêts pour la production');
} catch (Throwable $error) {
    $report($production ? 'fail' : 'warn', $error->getMessage(), $production
        ? 'L’application refusera de démarrer tant que ce point n’est pas corrigé.'
        : 'Bloquant seulement en production (ENVIRONMENT=prod).');
}

$keyringFile = $env('BYOK_KEK_KEYRING_FILE', 'var/security/byok-kek-keyring.json');
if ($keyringFile !== '' && preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $keyringFile) !== 1) {
    $keyringFile = $root . '/' . ltrim($keyringFile, '/');
}
try {
    (new EnvironmentKeyEncryptionKeyProvider(
        $env('BYOK_KEK_KEYRING', '{}'),
        (int) $env('BYOK_KEK_CURRENT_VERSION', '0'),
        $keyringFile,
        // As the app: outside prod the file's version applies. Never created here.
        !$production && is_file($keyringFile),
    ))->assertReady();
    $report('ok', 'Trousseau de chiffrement (BYOK) prêt');
} catch (Throwable) {
    $report($production ? 'fail' : 'warn', 'Trousseau de chiffrement (BYOK) incomplet',
        'Il faut BYOK_KEK_KEYRING ou le fichier ' . $keyringFile . ', et BYOK_KEK_CURRENT_VERSION égal à une version du trousseau. '
        . 'Si la base vient d’un autre serveur, copiez son trousseau : sans lui, les clés saisies dans l’admin ne se déchiffrent plus.');
}

// Base de données
$section('Base de données');
$database = null;
if (strtolower($env('DB_DRIVER', 'mysql')) === 'mysql') {
    try {
        $dsn = $env('DB_UNIX_SOCKET') !== ''
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $env('DB_UNIX_SOCKET'), $env('DB_NAME'), $env('DB_CHARSET', 'utf8mb4'))
            : sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $env('DB_HOST', '127.0.0.1'), $env('DB_PORT', '3306'), $env('DB_NAME'), $env('DB_CHARSET', 'utf8mb4'));
        $database = new PDO($dsn, $env('DB_USER'), $env('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        $report('ok', 'Connexion à ' . $env('DB_NAME') . ' sur ' . ($env('DB_UNIX_SOCKET') ?: $env('DB_HOST', '127.0.0.1')));
    } catch (Throwable $error) {
        $report('fail', 'Connexion à la base impossible', 'Vérifiez DB_HOST, DB_PORT, DB_NAME, DB_USER et DB_PASSWORD.');
    }
}
if ($database) {
    $tables = $database->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $report(in_array('migration', $tables, true) ? 'ok' : 'fail', count($tables) . ' tables', in_array('migration', $tables, true) ? '' : 'Base vide : lancez l’installeur, ou php bin/console migrations:migrate.');
    $packet = (int) $database->query("SELECT @@max_allowed_packet")->fetchColumn();
    $report($packet >= 64 * 1024 * 1024 ? 'ok' : 'warn', 'max_allowed_packet = ' . round($packet / 1048576) . ' Mo',
        $packet >= 64 * 1024 * 1024 ? '' : 'Montez-le à 64 Mo ([mysqld] max_allowed_packet=64M) : un résultat de connecteur plus gros fige un travail d’Agent.');
    if (in_array('option', $tables, true)) {
        $site = $database->query("SELECT value FROM `option` WHERE `key` = 'site'")->fetchColumn();
        $domain = is_string($site) ? (json_decode($site, true)['domain'] ?? '') : '';
        $report($domain !== '' ? 'ok' : 'warn', 'Domaine du site' . ($domain !== '' ? ' : ' . $domain : ' non réglé'), $domain !== '' ? '' : 'Réglez-le dans Admin › Paramètres › Général.');
    }
}

// Fichiers
$section('Fichiers');
foreach (['var', 'var/cache', 'var/log', 'public/uploads'] as $directory) {
    $path = $root . '/' . $directory;
    $writable = is_dir($path) && is_writable($path);
    $report($writable ? 'ok' : 'fail', $directory . ($writable ? ' accessible en écriture' : ' absent ou en lecture seule'), $writable ? '' : 'Créez-le et donnez-le en écriture à l’utilisateur du serveur web.');
}
$registry = ModelRegistry::storedPath($root);
$report(is_file($registry) ? 'ok' : 'warn', 'Registre des modèles' . (is_file($registry) ? ' (' . substr($registry, strlen($root) + 1) . ')' : ' absent'),
    is_file($registry) ? '' : 'Rien n’est encore réglé dans Admin › Modèles. À la migration d’un serveur, copiez var/registry/registry.json avec le trousseau.');

// Services
$section('Services');
$temporalUsed = in_array($env('WATCH_ORCHESTRATOR'), ['temporal'], true) || $env('AGENT_WORK_PROFILE') !== '' || $env('TEMPORAL_ADDRESS') !== '';
if ($temporalUsed) {
    [$host, $port] = array_pad(explode(':', $env('TEMPORAL_ADDRESS', '127.0.0.1:7233'), 2), 2, '7233');
    $socket = @fsockopen($host, (int) $port, $errno, $errstr, 3);
    $report($socket ? 'ok' : 'warn', 'Temporal joignable sur ' . $host . ':' . $port, $socket ? '' : 'Démarrez Temporal : sans lui, ni les Agents ni les veilles ne tournent.');
    if ($socket) { fclose($socket); }
}
foreach (['AGENT_WORK_MCP_SECRET' => 'passerelle MCP des Agents', 'AGENT_WORK_WEBHOOK_SECRET' => 'webhooks OpenAI des Agents', 'AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET' => 'webhooks Claude des Agents'] as $name => $purpose) {
    $value = $env($name);
    $report($value === '' ? 'warn' : (strlen($value) >= 32 ? 'ok' : 'fail'), $name . ($value === '' ? ' absent' : ''),
        $value === '' ? 'Nécessaire pour ' . $purpose . ' ; au moins 32 caractères aléatoires.' : (strlen($value) >= 32 ? '' : 'Au moins 32 caractères aléatoires.'));
}

// AX BRAIN : deux réglages sans lesquels le module se tait en production.
if ($flag('PINECONE_GLOBAL_ENABLED')) {
    $section('AX BRAIN');
    $models = $env('INTERNAL_KNOWLEDGE_MODELS');
    if ($models === '' && $database) {
        $knowledge = $database->query("SELECT value FROM `option` WHERE `key` = 'knowledge'")->fetchColumn();
        $models = implode(',', (array) (is_string($knowledge) ? (json_decode($knowledge, true)['internal_models'] ?? []) : []));
    }
    $report($models !== '' ? 'ok' : ($production ? 'fail' : 'warn'), 'Modèles autorisés à lire les documents' . ($models !== '' ? ' : ' . $models : ' : aucun'),
        $models !== '' ? '' : 'Hors développement, une liste vide n’autorise aucun modèle : AX BRAIN n’est jamais proposé. Renseignez INTERNAL_KNOWLEDGE_MODELS ou Admin › Pinecone.');
    $scanner = $env('MICROSOFT_IMPORT_SCANNER_COMMAND');
    $scannerReady = $scanner !== '' && is_file($scanner) && is_executable($scanner);
    $report($scannerReady ? 'ok' : ($production ? 'fail' : 'warn'), 'Antivirus des imports' . ($scanner !== '' ? ' : ' . $scanner : ' non réglé'),
        $scannerReady ? '' : 'Chaque fichier SharePoint est analysé avant indexation : sans antivirus, aucun import n’aboutit. Sur un VPS : MICROSOFT_IMPORT_SCANNER_COMMAND=/usr/local/bin/avatawork-scan (installé par provision-vps.sh).');
}

echo "\n" . ($failures === 0 ? 'Serveur prêt.' : $failures . ' point(s) à corriger avant de mettre en ligne.') . "\n";
exit($failures === 0 ? 0 : 1);
