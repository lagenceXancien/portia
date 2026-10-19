<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use RuntimeException;

final class MicrosoftDelegatedConsentException extends RuntimeException
{
    public const TRANSACTION = 'transaction';
    public const CONNECTION = 'connection';
    public const TOKEN = 'token';
    public const ACCOUNT_MISMATCH = 'account_mismatch';
    public const ACCOUNT_LINKED = 'account_linked';
    public const IDENTITY = 'identity';
    public const PERMISSIONS = 'permissions';

    public function __construct(public readonly string $publicCode)
    {
        parent::__construct('Microsoft delegated consent was rejected.');
    }
}
