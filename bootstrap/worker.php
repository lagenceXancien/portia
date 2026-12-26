<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;

/**
 * For an engine that lives for days: gives the asked service of the application, started again once a database error
 * has closed its EntityManager. Doctrine never opens it again by itself: one refused writing stopped every work
 * given to that engine until someone restarted it (real trial of 24/12).
 */
return static function (string $service): object {
    static $app = null;
    static $made = [];
    if (!$app?->get(EntityManagerInterface::class)->isOpen()) {
        $app = require __DIR__ . '/app.php';
        $made = [];
    }

    return $made[$service] ??= $app->get($service);
};
