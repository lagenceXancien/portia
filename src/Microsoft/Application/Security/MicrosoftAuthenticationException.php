<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use RuntimeException;

final class MicrosoftAuthenticationException extends RuntimeException
{
    public const TOKEN_INVALID = 'ENTRA_TOKEN_INVALID';
    public const TENANT_MISMATCH = 'TENANT_MISMATCH';
    public const TENANT_NOT_ONBOARDED = 'TENANT_NOT_ONBOARDED';
    public const ROLE_MISSING = 'ROLE_MISSING';
    public const GROUP_CLAIMS_INCOMPLETE = 'GROUP_CLAIMS_INCOMPLETE';
    public const CONNECTION_SUSPENDED = 'CONNECTION_SUSPENDED';

    public function __construct(public readonly string $publicCode, ?\Throwable $previous = null)
    {
        parent::__construct('Microsoft authentication was rejected.', 0, $previous);
    }
}
