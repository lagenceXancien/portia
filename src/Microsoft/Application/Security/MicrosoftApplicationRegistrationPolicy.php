<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use DomainException;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;

final class MicrosoftApplicationRegistrationPolicy
{
    /** @return array{sso:MicrosoftClientId,delegated:MicrosoftClientId,service:MicrosoftClientId} */
    public function validate(string $sso, string $delegated, string $service): array
    {
        $ids = [
            'sso' => new MicrosoftClientId($sso),
            'delegated' => new MicrosoftClientId($delegated),
            'service' => new MicrosoftClientId($service),
        ];
        if (
            $ids['sso']->equals($ids['delegated'])
            || $ids['sso']->equals($ids['service'])
            || $ids['delegated']->equals($ids['service'])
        ) {
            throw new DomainException('Microsoft SSO, Delegated and Service applications must be distinct.');
        }

        return $ids;
    }
}
