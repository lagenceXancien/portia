<?php

declare(strict_types=1);

namespace Plugin\Application\Services;

use Easy\Container\Attributes\Inject;
use Plugin\Domain\Context;
use Plugin\Domain\Exceptions\PluginComposerFileNotFoundException;
use Plugin\Domain\Exceptions\PluginNotFoundException;
use Plugin\Domain\Hooks\ActivateHookInterface;
use Plugin\Domain\Hooks\DeactivateHookInterface;
use Plugin\Domain\Hooks\InstallHookInterface;
use Plugin\Domain\Hooks\UninstallHookInterface;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Domain\ValueObjects\Name;
use Plugin\Infrastructure\Helpers\ComposerAutoloadInvalidator;
use Plugin\Infrastructure\Helpers\PluginAutoloadRegistrar;
use Plugin\Infrastructure\PluginLoader;

class PluginHookRunner
{
    public function __construct(
        private PluginRepositoryInterface $repo,
        private PluginLoader $loader,
        private ComposerAutoloadInvalidator $autoloadInvalidator,

        #[Inject('config.dirs.extensions')]
        private string $extDir,

        #[Inject('config.dirs.artifacts')]
        private string $artifactsDir,
    ) {}

    public function invalidateAutoload(): void
    {
        $this->autoloadInvalidator->invalidate();
    }

    /**
     * @throws PluginComposerFileNotFoundException
     */
    public function loadFromDisk(string|Name $name): PluginWrapper
    {
        $name = $name instanceof Name ? $name : new Name($name);
        $pluginPath = $this->resolvePluginPath($name->value);

        if ($pluginPath === null) {
            throw new PluginNotFoundException($name->value);
        }

        $this->invalidateAutoload();
        PluginAutoloadRegistrar::register($pluginPath);

        $context = new Context($pluginPath);

        return $this->loader->load($context);
    }

    /**
     * @throws PluginNotFoundException
     */
    public function resolve(string|Name $name): PluginWrapper
    {
        $name = $name instanceof Name ? $name : new Name($name);

        try {
            return $this->repo->ofName($name);
        } catch (PluginNotFoundException) {
            return $this->loadFromDisk($name);
        }
    }

    public function install(string|Name $name): PluginWrapper
    {
        $pw = $this->loadFromDisk($name);
        $plugin = $pw->plugin;

        if ($plugin instanceof InstallHookInterface) {
            $plugin->install($pw->context);
        }

        return $pw;
    }

    public function uninstall(string|Name $name): void
    {
        $pw = $this->resolve($name);
        $plugin = $pw->plugin;

        if ($plugin instanceof UninstallHookInterface) {
            $plugin->uninstall($pw->context);
        }
    }

    public function activate(PluginWrapper $pw): void
    {
        $plugin = $pw->plugin;

        if ($plugin instanceof ActivateHookInterface) {
            $plugin->activate($pw->context);
        }
    }

    public function deactivate(PluginWrapper $pw): void
    {
        $plugin = $pw->plugin;

        if ($plugin instanceof DeactivateHookInterface) {
            $plugin->deactivate($pw->context);
        }
    }

    private function resolvePluginPath(string $name): ?string
    {
        $extensionPath = $this->extDir . '/' . $name;

        if (is_dir($extensionPath)) {
            return $extensionPath;
        }

        // During CLI composer install the extension symlink may not exist yet.
        $artifactsPath = $this->artifactsDir . '/' . $name;

        if (is_dir($artifactsPath)) {
            return $artifactsPath;
        }

        return null;
    }
}
