<?php

declare(strict_types=1);

// Parses Twig templates without rendering them, so a merge that leaves a
// duplicated block, an unclosed tag or conflict markers fails fast.
// Usage: php scripts/fusion-v5-twig-lint.php [file-or-dir ...]   (default: resources/views)

require __DIR__ . '/../vendor/autoload.php';

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

$root = realpath(__DIR__ . '/../resources/views');
$loader = new FilesystemLoader($root);
$loader->addPath($root, '__main__');
$twig = new Environment($loader, ['autoescape' => false]);
// App extensions are not booted here: accept any function, filter or test name.
$twig->registerUndefinedFunctionCallback(fn(string $n) => new TwigFunction($n, fn() => null, ['is_variadic' => true]));
$twig->registerUndefinedFilterCallback(fn(string $n) => new TwigFilter($n, fn() => null, ['is_variadic' => true]));
$twig->registerUndefinedTokenParserCallback(fn() => false);
if (method_exists($twig, 'registerUndefinedTestCallback')) {
    $twig->registerUndefinedTestCallback(fn(string $n) => new TwigTest($n, fn() => false));
}

$targets = array_slice($argv, 1) ?: [$root];
$files = [];
foreach ($targets as $t) {
    if (is_dir($t)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($t)) as $f) {
            if (str_ends_with((string) $f, '.twig')) { $files[] = (string) $f; }
        }
    } else {
        $files[] = $t;
    }
}

$bad = 0;
foreach ($files as $file) {
    $code = file_get_contents($file);
    if (preg_match('/^(<<<<<<<|=======|>>>>>>>)( |$)/m', $code)) {
        echo "MARKERS  $file\n";
        $bad++;
        continue;
    }
    try {
        $twig->parse($twig->tokenize(new Source($code, basename($file), $file)));
    } catch (Throwable $e) {
        echo "ERROR    $file: " . $e->getMessage() . "\n";
        $bad++;
    }
}
echo count($files) . " templates, $bad with errors\n";
exit($bad > 0 ? 1 : 0);
