<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Easy\Container\Attributes\Inject;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\ServiceProviderInterface;

class LoggerServiceProvider implements ServiceProviderInterface
{
    /**
     * @param string $logDir
     * @return void
     */
    public function __construct(
        #[Inject('config.dirs.log')]
        private string $logDir,
    ) {
    }

    /** @inheritDoc */
    public function register(Application $app): void
    {
        $maxFiles = max(1, (int) env('LOG_MAX_FILES', 14));
        $errorMaxFiles = max(1, (int) env('LOG_ERROR_MAX_FILES', 30));

        $logger = new Logger('app');

        $logger->pushHandler(new RotatingFileHandler(
            $this->logDir . '/app.log',
            $maxFiles,
            Level::Debug,
        ));

        $logger->pushHandler(new RotatingFileHandler(
            $this->logDir . '/error.log',
            $errorMaxFiles,
            Level::Error,
            bubble: false,
        ));

        $logger->pushProcessor(new PsrLogMessageProcessor());

        $app->set(LoggerInterface::class, $logger);
    }
}
