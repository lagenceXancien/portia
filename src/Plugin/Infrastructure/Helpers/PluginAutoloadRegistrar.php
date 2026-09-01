<?php

declare(strict_types=1);

namespace Plugin\Infrastructure\Helpers;

use Composer\Autoload\ClassLoader;

class PluginAutoloadRegistrar
{
    private static ?ClassLoader $loader = null;

    public static function register(string $pluginPath): void
    {
        $composerJson = rtrim($pluginPath, '/') . '/composer.json';

        if (!is_file($composerJson)) {
            return;
        }

        $json = json_decode((string) file_get_contents($composerJson), true);

        if (!is_array($json)) {
            return;
        }

        $psr4 = $json['autoload']['psr-4'] ?? [];

        if ($psr4 === []) {
            return;
        }

        if (self::$loader === null) {
            self::$loader = new ClassLoader();
            self::$loader->register(true);
        }

        $base = rtrim($pluginPath, '/');

        foreach ($psr4 as $namespace => $dir) {
            self::$loader->addPsr4($namespace, $base . '/' . trim($dir, '/'));
        }
    }
}
