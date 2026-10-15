<?php

declare(strict_types=1);

// Applique scripts/icons-v5-map.txt au code front.
// Usage : php scripts/align-icons-v5.php [--dry-run]
//
// Garde-fous, parce que la carte inverse une décision prise fichier par fichier :
//  - une ligne présente mot pour mot dans la version 5 (la branche locale upstream/*)
//    n'est jamais touchée : ses icônes sont déjà celles de la version 5, y compris
//    ses cercles volontaires (choix unique des questions, boutons radio) ;
//  - la case vide `circle` ne devient carrée que si une coche est à ±3 lignes ;
//  - comme scripts/align-icons.sh, le nom nu d'une icône (icon="…", 'icon' => '…',
//    new Item(…)) n'est renommé que sur les lignes qui parlent d'icône.

$root = dirname(__DIR__);
chdir($root);
$dry = in_array('--dry-run', $argv, true);

$map = [];
foreach (file('scripts/icons-v5-map.txt', FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim(preg_replace('/#.*/', '', $line));
    if ($line !== '') {
        [$from, $to] = preg_split('/\s+/', $line);
        $map[$from] = $to;
    }
}

$upstreamRef = trim((string) shell_exec('git for-each-ref --count=1 --format=%(refname:short) refs/heads/upstream/'));
if ($upstreamRef === '') {
    exit("branche upstream/* introuvable
");
}

$upstreamLines = static function (string $path) use ($upstreamRef): array {
    $blob = shell_exec('git show "' . $upstreamRef . ':' . $path . '" 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    return $blob === null ? [] : array_flip(array_map('trim', explode("\n", $blob)));
};

$files = array_filter(
    explode("\n", trim((string) shell_exec('git ls-files resources src'))),
    static fn (string $f): bool => preg_match('/\.(twig|js|jsx|php|json)$/', $f) === 1
        && preg_match('~assets/css/icons|assets/locales/~', $f) !== 1
);

$changedFiles = 0;
$changedLines = 0;
foreach ($files as $file) {
    $lines = explode("\n", file_get_contents($file));
    if (!preg_grep('/ti-|[Ii]con|new Item\(|"[a-z-]+"/', $lines)) {
        continue;
    }
    $v5 = null;
    $touched = false;

    foreach ($lines as $i => $line) {
        $new = $line;
        foreach ($map as $from => $to) {
            $class = '/ti-' . preg_quote($from, '/') . '(?=[^a-z0-9-]|$)/';
            $bare = '/(["\'])' . preg_quote($from, '/') . '\1/';
            $iconLine = preg_match('/[Ii]con|new Item\(/', $line) === 1;
            if (!preg_match($class, $new) && !($iconLine && preg_match($bare, $new))) {
                continue;
            }
            if ($from === 'circle') {
                $near = implode("\n", array_slice($lines, max(0, $i - 3), 7));
                if (!preg_match('/(circle|square-rounded)-check-filled/', $near)) {
                    continue;
                }
            }
            $v5 ??= $upstreamLines($file);
            if (isset($v5[trim($line)])) {
                continue 2;
            }
            $new = preg_replace($class, 'ti-' . $to, $new);
            if ($iconLine) {
                $new = preg_replace($bare, '${1}' . $to . '${1}', $new);
            }
        }
        if ($new !== $line) {
            $lines[$i] = $new;
            $touched = true;
            $changedLines++;
        }
    }

    if ($touched) {
        $changedFiles++;
        if (!$dry) {
            file_put_contents($file, implode("\n", $lines));
        }
    }
}

echo ($dry ? '[dry-run] ' : '') . "$changedLines lignes dans $changedFiles fichiers\n";
