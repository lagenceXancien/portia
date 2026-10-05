<?php

declare(strict_types=1);

use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\CronRunGuard;
use Cron\Infrastructure\CronRunner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

// Application start timestamp
define('APP_START', microtime(true));

/** @var ContainerInterface $container */
$container = include __DIR__ . '/bootstrap/app.php';

// One instance at a time runs the scheduled tasks (US-090): with several
// application containers, the others leave this tick to the one that holds
// the lock of the database.
$guard = null;
try {
    /** @var EntityManagerInterface $em */
    $em = $container->get(EntityManagerInterface::class);
    $guard = new CronRunGuard($em->getConnection());
} catch (NotFoundExceptionInterface) {
    // No database yet: nothing to coordinate.
}

if ($guard !== null && !$guard->acquire(time())) {
    exit(0);
}

$failed = [];
try {
    // Each task runs in its own try/catch (C2-36): a failing task is logged
    // as an alert and does not stop the tasks after it.
    /** @var CronRunner $runner */
    $runner = $container->get(CronRunner::class);
    $failed = $runner->run(new CronEvent());

    try {
        // Persist data
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $em->flush();
    } catch (NotFoundExceptionInterface) {
        // Do nothing
    }
} finally {
    $guard?->release();
}

exit($failed === [] ? 0 : 1);
