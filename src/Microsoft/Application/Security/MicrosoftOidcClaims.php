<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use DateTimeImmutable;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

final readonly class MicrosoftOidcClaims
{
    /**
     * @param list<string> $roles
     * @param list<MicrosoftObjectId> $groups
     */
    public function __construct(
        public MicrosoftTenantId $tenantId,
        public MicrosoftObjectId $objectId,
        public array $roles,
        public array $groups,
        public ?string $displayName,
        public ?string $givenName,
        public ?string $familyName,
        public ?DateTimeImmutable $authenticatedAt = null,
        public ?string $email = null,
        public ?string $preferredUsername = null,
    ) {
    }

    public function hasAdmissionRole(): bool
    {
        return in_array('Avatawork.User', $this->roles, true)
            || in_array('Avatawork.TenantAdmin', $this->roles, true);
    }
}
