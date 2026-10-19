<?php

declare(strict_types=1);

// Put version 5's icons back on markup that came from version 5.
// Usage : php scripts/restore-v5-icons.php [--dry-run]
//
// Avatawork once renamed icons across the whole front (the retired "ChatGPT"
// map: brain → bulb, test-pipe → flask, device-floppy → check…). The rule is now
// that version 5 wins on design. Guessing the reverse of a many-to-one rename is
// unsafe, so this uses version 5 itself as the oracle: in a file version 5 also
// has, a line that differs from one of version 5's lines only by its icon names
// takes version 5's line back. Lines Avatawork wrote itself are left alone.

$root = dirname(__DIR__);
chdir($root);
$dry = in_array('--dry-run', $argv, true);

$upstream = trim((string) shell_exec('git for-each-ref --count=1 --format=%(refname:short) refs/heads/upstream/'));
if ($upstream === '') {
    exit("branche upstream/* introuvable\n");
}

$normalise = static fn (string $line): string => preg_replace('/\bti-[a-z0-9-]+/', 'ti-·', trim($line));

$files = array_filter(
    explode("\n", trim((string) shell_exec('git ls-files resources'))),
    static fn (string $f): bool => preg_match('/\.(twig|js|jsx)$/', $f) === 1
);

$changedLines = 0;
$changedFiles = 0;
foreach ($files as $file) {
    $ours = file_get_contents($file);
    if (!str_contains($ours, 'ti-')) {
        continue;
    }
    $theirs = shell_exec('git show "' . $upstream . ':' . $file . '" 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    if (!$theirs) {
        continue;
    }

    // Version 5 lines by their icon-free shape; a shape seen twice with
    // different icons is ambiguous and skipped.
    $byShape = [];
    foreach (explode("\n", $theirs) as $line) {
        if (!str_contains($line, 'ti-')) {
            continue;
        }
        $key = $normalise($line);
        $byShape[$key] = isset($byShape[$key]) && $byShape[$key] !== trim($line) ? false : trim($line);
    }

    $lines = explode("\n", $ours);

    // The same guard on our side: a shape our file uses with several icons
    // (a list of `<i class="ti ti-…">` rows) says nothing about which is which.
    $ourShapes = [];
    foreach ($lines as $line) {
        if (str_contains($line, 'ti-')) {
            $ourShapes[$normalise($line)][trim($line)] = true;
        }
    }

    $touched = false;
    foreach ($lines as $i => $line) {
        if (!str_contains($line, 'ti-')) {
            continue;
        }
        $key = $normalise($line);
        // Too little around the icon to be sure it is the same line.
        if (strlen($key) < 40 || count($ourShapes[$key]) > 1) {
            continue;
        }
        $v5 = $byShape[$key] ?? null;
        if (!is_string($v5) || $v5 === trim($line)) {
            continue;
        }
        preg_match('/^\s*/', $line, $indent);
        $lines[$i] = $indent[0] . $v5;
        $touched = true;
        $changedLines++;
        if ($dry && $changedLines <= 25) {
            echo "$file:" . ($i + 1) . "\n  - " . trim($line) . "\n  + $v5\n";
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
