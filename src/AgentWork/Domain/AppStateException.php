<?php

declare(strict_types=1);

namespace AgentWork\Domain;

use RuntimeException;

/** An application an action cannot use as things stand (28/12), and in which state it is. */
final class AppStateException extends RuntimeException
{
    public const TO_CONNECT = 'to_connect';
    public const EXPIRED = 'expired';
    public const REFUSED = 'refused';
    public const PLAN = 'plan';
    /** The application is there; it has no such action. */
    public const UNKNOWN = 'unknown';

    public function __construct(public readonly string $state, string $message)
    {
        parent::__construct($message);
    }
}
