<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the real cron.php in its own process, with a stand-in bootstrap/app.php:
 * a real CronRunner and a real EntityManager on SQLite that records its
 * flushes. Pins the guard of the final flush: a task that leaves a transaction
 * open (deadlock inside a savepoint) must not get the pending writes flushed
 * into it, and a healthy run still gets its final flush.
 */
final class CronEntryPointFinalFlushTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/avatawork-cron-flush-' . bin2hex(random_bytes(8));
        mkdir($this->dir . '/bootstrap', 0700, true);
        copy(dirname(__DIR__, 3) . '/cron.php', $this->dir . '/cron.php');
    }

    protected function tearDown(): void
    {
        foreach (['/cron.php', '/bootstrap/app.php', '/flushes.log', '/var/lock/central-cron.lock', '/var/lock/central-cron-completed.json'] as $file) {
            if (is_file($this->dir . $file)) {
                unlink($this->dir . $file);
            }
        }
        foreach (['/var/lock', '/var', '/bootstrap', ''] as $sub) {
            if (is_dir($this->dir . $sub)) {
                rmdir($this->dir . $sub);
            }
        }
    }

    public function testATaskThatLeavesATransactionOpenGetsNoFinalFlush(): void
    {
        $process = $this->runCron(<<<'PHP'
            static function () use ($connection): void {
                $connection->beginTransaction();
                $connection->beginTransaction();
                throw new RuntimeException('deadlock victim');
            },
            static function () use ($flushes): void {
                file_put_contents($flushes, "second task ran\n", FILE_APPEND);
            },
            PHP);

        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame('', $this->flushes(), 'nothing is flushed into the open transaction, and the next task waits');
        self::assertFileExists($this->dir . '/var/lock/central-cron-completed.json');
    }

    public function testAHealthyRunIsFlushedOnceAtTheEnd(): void
    {
        $process = $this->runCron(<<<'PHP'
            static function () use ($connection): void {
                $connection->transactional(static fn () => null);
            },
            static function () use ($flushes): void {
                file_put_contents($flushes, "second task ran\n", FILE_APPEND);
            },
            PHP);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertSame("second task ran\nflush\n", $this->flushes());
    }

    private function runCron(string $listeners): Process
    {
        $root = var_export(dirname(__DIR__, 3), true);
        $flushes = var_export($this->dir . '/flushes.log', true);
        file_put_contents($this->dir . '/bootstrap/app.php', <<<PHP
            <?php
            declare(strict_types=1);
            require {$root} . '/bootstrap/autoload.php';

            use Cron\Infrastructure\CronRunner;
            use Doctrine\DBAL\DriverManager;
            use Doctrine\ORM\Decorator\EntityManagerDecorator;
            use Doctrine\ORM\EntityManager;
            use Doctrine\ORM\EntityManagerInterface;
            use Doctrine\ORM\ORMSetup;
            use Psr\EventDispatcher\ListenerProviderInterface;

            \$flushes = {$flushes};
            \$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            \$em = new class (new EntityManager(\$connection, ORMSetup::createAttributeMetadataConfiguration([], true)), \$flushes) extends EntityManagerDecorator {
                public function __construct(EntityManagerInterface \$wrapped, private string \$log)
                {
                    parent::__construct(\$wrapped);
                }

                public function flush(): void
                {
                    file_put_contents(\$this->log, "flush\\n", FILE_APPEND);
                    parent::flush();
                }
            };
            \$listeners = [
            {$listeners}
            ];
            \$provider = new class (\$listeners) implements ListenerProviderInterface {
                public function __construct(private array \$listeners) {}
                public function getListenersForEvent(object \$event): iterable { return \$this->listeners; }
            };
            \$container = new Easy\Container\Container();
            \$container->set(EntityManagerInterface::class, \$em);
            \$container->set(CronRunner::class, new CronRunner(\$provider, null, \$em));

            return \$container;
            PHP);

        $process = new Process([PHP_BINARY, $this->dir . '/cron.php'], dirname(__DIR__, 3));
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    private function flushes(): string
    {
        return is_file($this->dir . '/flushes.log') ? (string) file_get_contents($this->dir . '/flushes.log') : '';
    }
}
