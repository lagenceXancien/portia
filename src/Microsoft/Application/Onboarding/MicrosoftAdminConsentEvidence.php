<?php

declare(strict_types=1);

namespace Microsoft\Application\Onboarding;

use DateTimeImmutable;
use DomainException;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

final readonly class MicrosoftAdminConsentEvidence
{
    private function __construct(
        public MicrosoftTenantId $tenantId,
        public string $correlationId,
        public DateTimeImmutable $verifiedAt,
    ) {
    }

    public static function fromConsumedCallback(
        MicrosoftTenantId $tenantId,
        string $correlationId,
        bool $stateWasConsumed,
        bool $adminConsentWasGranted,
    ): self {
        if (!$stateWasConsumed || !$adminConsentWasGranted) {
            throw new DomainException('Verified admin consent evidence is required.');
        }
        if (preg_match('/\A[a-zA-Z0-9._-]{8,128}\z/D', $correlationId) !== 1) {
            throw new DomainException('Invalid consent correlation identifier.');
        }

        return new self($tenantId, $correlationId, new DateTimeImmutable());
    }
}
