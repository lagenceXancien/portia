<?php

declare(strict_types=1);

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

// A manual CLI run and the OS scheduler must not overlap on this host.
$cronLockDirectory = __DIR__ . '/var/lock';
if (!is_dir($cronLockDirectory) && !mkdir($cronLockDirectory, 0700, true) && !is_dir($cronLockDirectory)) {
    throw new RuntimeException('Cron lock directory is unavailable.');
}
$cronLock = fopen($cronLockDirectory . '/central-cron.lock', 'c');
if ($cronLock === false) { throw new RuntimeException('Cron lock is unavailable.'); }
if (!flock($cronLock, LOCK_EX | LOCK_NB)) {
    fclose($cronLock);
    exit(0);
}
// The OS releases this lock even when a process is interrupted.
register_shutdown_function(static function () use ($cronLock): void {
    flock($cronLock, LOCK_UN);
    fclose($cronLock);
});
// Application start timestamp
define('APP_START', microtime(true));

/** @var ContainerInterface $container */
$container = include __DIR__ . '/bootstrap/app.php';

// Chaque tâche dans son propre try/catch : un échec n'arrête plus les
// suivantes (audit C2-36).
/** @var CronRunner $runner */
$runner = $container->get(CronRunner::class);
$failed = $runner->run(new CronEvent());

try {
    // Persist data
    /** @var EntityManagerInterface $em */
    $em = $container->get(EntityManagerInterface::class);
    // Fermé par une tâche en échec : il n'y a plus rien de sûr à écrire.
    if ($em->isOpen()) {
        $em->flush();
    }
} catch (NotFoundExceptionInterface) {
    // Do nothing
}

file_put_contents(__DIR__ . '/var/lock/central-cron-completed.json', json_encode([
    'completed_at' => gmdate(DATE_ATOM),
    'duration_seconds' => round(microtime(true) - APP_START, 3),
], JSON_THROW_ON_ERROR));

exit($failed === [] ? 0 : 1);
