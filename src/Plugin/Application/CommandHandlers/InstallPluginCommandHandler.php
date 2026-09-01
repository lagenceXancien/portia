<?php

declare(strict_types=1);

namespace Plugin\Application\CommandHandlers;

use Easy\Container\Attributes\Inject;
use Plugin\Application\Commands\InstallPluginCommand;
use Plugin\Application\Services\PluginHookRunner;
use Plugin\Domain\Context;
use Plugin\Domain\ValueObjects\Status;
use Plugin\Infrastructure\Helpers\ComposerHelper;
use Ramsey\Uuid\Nonstandard\Uuid;
use RuntimeException;
use Shared\Infrastructure\CacheManager;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

class InstallPluginCommandHandler
{
    public function __construct(
        private ComposerHelper $helper,
        private CacheManager $cache,
        private FileSystemInterface $fs,
        private PluginHookRunner $hooks,

        #[Inject('config.dirs.extensions')]
        private string $extDir
    ) {}

    public function handle(InstallPluginCommand $cmd): void
    {
        $pluginPath = $this->extDir . '/' . $cmd->name->value;
        $pluginFsPath = 'extra/extensions/' . $cmd->name->value;
        $backupDir = null;

        if ($this->fs->directoryExists($pluginFsPath)) {
            $backupDir = '/var/plugin-backup/' . Uuid::uuid4()->toString();
            $this->backupDirectory($pluginFsPath, $backupDir);

            // Remove the path-repo copy so Composer resolves the uploaded
            // artifact version instead of the already-installed extension.
            $this->fs->deleteDirectory($pluginFsPath);
        }

        try {
            $packageSpec = $cmd->name->value;
            if ($cmd->version->value !== null) {
                $packageSpec .= ':' . $cmd->version->value;
            }

            $output = new BufferedOutput();
            $code = $this->helper->require($packageSpec, $output);

            if ($code !== 0) {
                throw new RuntimeException(
                    "Failed to install plugin with following code: " . $output->fetch()
                );
            }

            $context = new Context($pluginPath);
            $context->setStatus(Status::INACTIVE);

            $this->hooks->install($cmd->name);

            $this->cache->clearCache();
        } catch (Throwable $th) {
            if ($backupDir !== null) {
                if ($this->fs->directoryExists($pluginFsPath)) {
                    $this->fs->deleteDirectory($pluginFsPath);
                }

                $this->restoreDirectory($pluginFsPath, $backupDir);
            }

            throw $th;
        } finally {
            if ($backupDir !== null && $this->fs->directoryExists($backupDir)) {
                $this->fs->deleteDirectory($backupDir);
            }
        }
    }

    private function backupDirectory(string $path, string $backupDir): void
    {
        foreach ($this->fs->listContents($path, true) as $file) {
            if ($file->isDir()) {
                continue;
            }

            $this->fs->copy($file->path(), $backupDir . '/' . $file->path());
        }
    }

    private function restoreDirectory(string $path, string $backupDir): void
    {
        foreach ($this->fs->listContents($backupDir . '/' . $path, true) as $file) {
            if ($file->isDir()) {
                continue;
            }

            $this->fs->copy($file->path(), substr($file->path(), strlen($backupDir)));
        }
    }
}
