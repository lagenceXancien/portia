<?php

declare(strict_types=1);

namespace Migrations\Update;

use Easy\Container\Attributes\Inject;
use Easy\Menv\Env;
use Shared\Infrastructure\Crypto\KeyProvider;
use Shared\Infrastructure\Migrations\MigrationInterface;
use Throwable;

/**
 * Give an existing installation its encryption key.
 *
 * Connectors store members' credentials for third-party services, and never
 * without encryption. New installations get the key from the installer;
 * installations from before 5.1 have none, so every connector would refuse
 * to connect until someone ran `php bin/console app:generate-key`.
 *
 * Never replaces a key that is already set: everything encrypted with it
 * would become unreadable.
 *
 * Runs once. If .env cannot be written, the admin Connectors page says so
 * and shows the command to run instead.
 */
class Version50100 implements MigrationInterface
{
    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {}

    public function up(): void
    {
        $existing = env(KeyProvider::ENV_NAME);

        if (is_string($existing) && trim($existing) !== '') {
            return;
        }

        $path = $this->rootDir . '/.env';

        if (!is_file($path) || !is_writable($path)) {
            return;
        }

        try {
            (new Env($path))
                ->set(KeyProvider::ENV_NAME, KeyProvider::generate())
                ->save();
        } catch (Throwable) {
            // The admin Connectors page reports the missing key.
        }
    }
}
