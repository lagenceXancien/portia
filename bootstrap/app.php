<?php

declare(strict_types=1);

use Easy\Container\Container;
use Plugin\Infrastructure\ThemePreviewResolver;
use Presentation\Cookies\PreviewCookie;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\ServiceProviderInterface;

// Make everything relative to the application root directory.
chdir(dirname(__DIR__));

// Configure class autoloading
require __DIR__ . '/autoload.php';

/** @var Container $container */
$container = require 'container.php';

/** @var (ServiceProviderInterface|string)[] $providers */
$providers = $container->get('providers');

/** @var (BootstrapperInterface|string)[] $bootstrappers */
$bootstrappers = $container->get('bootstrappers');

$previewCookie = $_COOKIE[PreviewCookie::NAME] ?? null;
$themePreviewResolver = new ThemePreviewResolver(
    $container->get('config.dirs.extensions')
);
if (
    is_string($previewCookie)
    && $themePreviewResolver->resolve($previewCookie) !== null
) {
    $container->set('option.theme', $previewCookie);
}

$app = new Application(
    $container,
    (bool) $container->get('config.enable_debugging')
);
$app->addServiceProvider(...$providers)
    ->addBootstrapper(...$bootstrappers)
    ->boot();

return $container;
