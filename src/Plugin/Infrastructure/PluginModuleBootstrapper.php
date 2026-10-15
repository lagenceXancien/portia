<?php

declare(strict_types=1);

namespace Plugin\Infrastructure;

use Application;
use Easy\Container\Attributes\Inject;
use Plugin\Domain\Context;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Infrastructure\Repositories\InMemory\PluginRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Twig\ThemeExtension;
use Throwable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class PluginModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ContainerInterface $container,
        private Environment $twig,
        private FilesystemLoader $loader,
        private ThemeExtension $themeExtension,
        private PluginHealthStore $healthStore,
        private ThemePreviewResolver $themePreviewResolver,
        private CacheItemPoolInterface $cache,
        #[Inject('config.dirs.extensions')]
        private string $extDir,
        #[Inject('option.theme')]
        private string $theme = 'avatawork/default',
        #[Inject('config.enable_debugging')]
        private bool $enableDebugging = false,
        #[Inject('version')]
        private string $appVersion = 'dev',
    ) {
    }

    public function bootstrap(): void
    {
        $this->app->set(
            PluginRepositoryInterface::class,
            PluginRepository::class,
        );

        $this->loadPlugins();
        $this->loadTheme();
    }

    public function loadPlugins(): void
    {
        $finder = new PluginFinder($this->cache);
        $plugins = $finder->findPlugins($this->extDir);

        /** @var PluginLoader */
        $loader = $this->container->get(PluginLoader::class);

        $state = new class {
            public ?Context $context = null;
        };

        if (!$this->enableDebugging) {
            $healthStore = $this->healthStore;
            $appVersion = $this->appVersion;

            register_shutdown_function(
                function () use ($state, $healthStore, $appVersion) {
                    $error = error_get_last();

                    if (
                        $state->context === null
                        || $error === null
                        || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)
                    ) {
                        return;
                    }

                    $healthStore->markFailed(
                        $state->context,
                        $error,
                        $appVersion
                    );
                }
            );
        }

        foreach ($plugins as $pluginPath) {
            try {
                // Context reads only composer.json — always safe, no class loading
                $state->context = new Context($pluginPath, $this->healthStore);

                // load(): loads entry class, adds to repo
                $pw = $loader->load($state->context);
            } catch (Throwable $th) {
                $state->context = null;

                if ($this->enableDebugging) {
                    throw $th;
                }

                continue;
            }

            if (!$pw->isBootable($this->enableDebugging)) {
                $state->context = null;
                continue;
            }

            $this->bootPlugin($pw, $state);
        }
    }

    private function bootPlugin(PluginWrapper $pw, object $state): void
    {
        // A fatal error during boot leaves the context available to the
        // shutdown handler. Successful or catchable boots always clear it.
        try {
            $pw->plugin?->boot($pw->context);
        } catch (Throwable $th) {
            if ($this->enableDebugging) {
                throw $th;
            }
        } finally {
            $state->context = null;
        }
    }

    public function loadTheme(): void
    {
        $this->twig->addExtension($this->themeExtension);

        $themePath = $this->themePreviewResolver->resolve($this->theme);

        if ($themePath !== null) {
            $this->loader->addPath(
                $themePath,
                'theme'
            );
        }
    }
}
