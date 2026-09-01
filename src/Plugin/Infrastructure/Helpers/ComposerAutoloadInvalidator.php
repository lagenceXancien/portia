<?php

declare(strict_types=1);

namespace Plugin\Infrastructure\Helpers;

use Easy\Container\Attributes\Inject;

class ComposerAutoloadInvalidator
{
    private const AUTOLOAD_FILES = [
        'vendor/composer/autoload_classmap.php',
        'vendor/composer/autoload_psr4.php',
        'vendor/composer/autoload_static.php',
    ];

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {}

    public function invalidate(): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }

        foreach (self::AUTOLOAD_FILES as $file) {
            $path = $this->rootDir . '/' . $file;

            if (is_file($path)) {
                opcache_invalidate($path, true);
            }
        }
    }
}
