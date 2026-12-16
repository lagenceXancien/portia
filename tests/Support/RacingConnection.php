<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Doctrine\DBAL\Connection;

/**
 * A connection that lets a test change the database just before one statement runs, as another request would between
 * a read and the write that follows it. Opened with DriverManager's `wrapperClass` on a file both sides can open.
 */
final class RacingConnection extends Connection
{
    /** @var null|Closure(string): void runs once, before the first statement containing $before */
    public ?Closure $race = null;

    public string $before = '';

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if ($this->race !== null && $this->before !== '' && str_contains($sql, $this->before)) {
            $race = $this->race;
            $this->race = null;
            $race($sql);
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
