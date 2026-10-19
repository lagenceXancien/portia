<?php

declare(strict_types=1);

use Gettext\Loader\StrictPoLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$sourceDir = $root . '/resources/assets/js';
$allowlistFile = $root . '/resources/assets/locales/dynamic-allowlist.json';
$outputDir = $root . '/resources/assets/locales/generated';
$checkOnly = in_array('--check', $argv, true);
$allowlist = json_decode((string) file_get_contents($allowlistFile), true, flags: JSON_THROW_ON_ERROR);
$keys = [];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $file) {
    if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['js', 'jsx'], true)) {
        continue;
    }

    $source = (string) file_get_contents($file->getPathname());
    $string = '(?:\'((?:\\\\.|[^\'\\\\])*)\'|"((?:\\\\.|[^"\\\\])*)")';
    // __('msg'), p__('ctx', 'msg') and n__('singular', 'plural', n). A context
    // key uses gettext's own glue, as translate.js looks it up. noop__('msg')
    // marks a server message the browser translates later (server-messages.js). translate('msg') is the
    // injected __ of a testable module (workspace-knowledge.js: 83 texts read in English by a French account).
    foreach (['__' => 1, 'noop__' => 1, 'translate' => 1, 'p__' => 2, 'n__' => 2] as $function => $arity) {
        $pattern = '/(?<![A-Za-z0-9_$])' . $function . '\(\s*' . $string
            . ($arity === 2 ? '\s*,\s*' . $string : '') . '/u';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $first = decodeJsString($match[1] !== '' ? $match[1] : ($match[2] ?? ''));
            if ($function === 'p__') {
                $second = decodeJsString(($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''));
                $keys[$first . "\x04" . $second] = true;
            } else {
                $keys[$first] = true;
            }
        }
    }
}

foreach ($allowlist['keys'] ?? [] as $key) {
    if (is_string($key) && $key !== '') {
        $keys[$key] = true;
    }
}
// Le tri naturel insensible a la casse considere « Solide » et « solide »
// comme egales. PHP 8 conservant l'ordre d'insertion pour les elements egaux,
// leur position finale dependait de l'ordre d'enumeration des fichiers JS,
// qui n'est pas garanti sur Linux : les catalogues generes changeaient d'un
// checkout a l'autre et --check echouait par intermittence. Le strcmp final
// departage ces cas, sans modifier l'ordre de toutes les autres cles.
uksort($keys, static fn (string $a, string $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));

if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
    throw new RuntimeException('Unable to create locale output directory.');
}

$loader = new StrictPoLoader();
$localeDirs = glob($root . '/locale/*', GLOB_ONLYDIR) ?: [];
$expectedFiles = [];
foreach ($localeDirs as $localeDir) {
    $locale = basename($localeDir);
    $poFile = $localeDir . '/LC_MESSAGES/messages.po';
    if (!is_file($poFile)) {
        continue;
    }

    $catalog = $loader->loadFile($poFile);
    $messages = [];
    foreach (array_keys($keys) as $key) {
        [$context, $original] = str_contains($key, "\x04") ? explode("\x04", $key, 2) : [null, $key];
        $entry = $catalog->find($context, $original);
        $translation = $entry?->getTranslation();
        $translated = is_string($translation) && $translation !== '';
        // Plural and context entries carry their forms as an array, the shape
        // of V5's domain catalogue; a missing one falls back in translate.js.
        if ($entry?->getPlural() !== null || $context !== null) {
            $forms = [$translation, ...($entry?->getPluralTranslations() ?? [])];
            if ($translated && !in_array('', $forms, true)) {
                $messages[$key] = $forms;
            }
            continue;
        }
        $messages[$key] = $translated ? $translation : $key;
    }

    $file = $outputDir . '/' . $locale . '.json';
    $expectedFiles[] = $file;
    $json = json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($checkOnly) {
        if (!is_file($file) || file_get_contents($file) !== $json) {
            throw new RuntimeException(sprintf(
                '%s is stale. Run npm run assets:locales.',
                substr($file, strlen($root) + 1),
            ));
        }
    } else {
        file_put_contents($file, $json);
    }
}

if ($checkOnly) {
    $actualFiles = glob($outputDir . '/*.json') ?: [];
    sort($actualFiles);
    sort($expectedFiles);
    if ($actualFiles !== $expectedFiles) {
        throw new RuntimeException('Generated locale file list is stale. Run npm run assets:locales.');
    }
}

fwrite(STDOUT, sprintf(
    "Generated %d locale catalogs with %d static or allowlisted keys.\n",
    count($localeDirs),
    count($keys),
));

function decodeJsString(string $value): string
{
    return strtr($value, [
        '\\\\' => '\\',
        '\\n' => "\n",
        '\\r' => "\r",
        '\\t' => "\t",
        '\\"' => '"',
        "\\'" => "'",
    ]);
}
