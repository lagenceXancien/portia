<?php

declare(strict_types=1);

namespace Plugin\Application\CommandHandlers;

use Easy\Container\Attributes\Inject;
use Plugin\Application\Commands\UninstallPluginCommand;
use Plugin\Application\Services\PluginHookRunner;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Domain\ValueObjects\Type;
use Plugin\Infrastructure\Helpers\ComposerHelper;
use Plugin\Infrastructure\PluginHealthStore;
use RuntimeException;
use Shared\Infrastructure\CacheManager;
use Symfony\Component\Console\Output\BufferedOutput;

class UninstallPluginCommandHandler
{
    public function __construct(
        private PluginRepositoryInterface $repo,
        private ComposerHelper $helper,
        private CacheManager $cache,
        private PluginHealthStore $hs,
        private PluginHookRunner $hooks,

        #[Inject('config.dirs.extensions')]
        private string $extDir,

        #[Inject('option.theme')]
        private string $theme = 'avatawork/default',
    ) {
    }

    public function handle(UninstallPluginCommand $cmd): void
    {
        $pw = $this->repo->ofName($cmd->name);
        $context = $pw->context;

        if (
            $context->type == Type::THEME
            && $context->name->value == $this->theme
        ) {
            throw new RuntimeException("Cannot uninstall default theme");
        }

        $this->hooks->uninstall($cmd->name);

        $output = new BufferedOutput();
        $code = $this->helper->remove($context->name->value, $output);

        if ($code !== 0) {
            throw new RuntimeException(
                "Failed to remove plugin/theme with following code: " . $code
            );
        }

        // Remove plugin from filesystem
        $this->rrmdir($this->extDir . '/' . $context->name->value);

        $this->repo->remove($pw);

        // Clear health record so a reinstall gets a clean state
        $this->hs->clear($context);

        // Clear cache
        $this->cache->clearCache();
    }

    private function rrmdir($dir)
    {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    if (is_dir($dir . DIRECTORY_SEPARATOR . $object) && !is_link($dir . "/" . $object))
                        $this->rrmdir($dir . DIRECTORY_SEPARATOR . $object);
                    else
                        unlink($dir . DIRECTORY_SEPARATOR . $object);
                }
            }

            rmdir($dir);
        }
    }
}
