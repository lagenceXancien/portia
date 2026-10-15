<?php

declare(strict_types=1);

namespace Mcp\Domain\Exceptions;

use Exception;

/**
 * The connector has been switched off, by an administrator or by the
 * workspace that added it, and cannot be connected or used.
 */
class ConnectorDisabledException extends Exception
{
    public function __construct()
    {
        parent::__construct('This connector is turned off.');
    }
}
