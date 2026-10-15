<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\GraphScopeSet;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

interface MicrosoftTokenEndpointInterface
{
    public function exchangeDelegatedCode(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
        string $code,
        string $codeVerifier,
        string $redirectUri,
        GraphScopeSet $scopes,
    ): MicrosoftTokenResult;

    public function refreshDelegated(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
        string $refreshToken,
        GraphScopeSet $scopes,
    ): MicrosoftTokenResult;

    public function acquireApplication(
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $clientAssertion,
    ): MicrosoftTokenResult;
}
