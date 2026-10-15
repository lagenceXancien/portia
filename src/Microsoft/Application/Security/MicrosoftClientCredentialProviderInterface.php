<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

interface MicrosoftClientCredentialProviderInterface
{
    /** @return array{client_assertion_type:string,client_assertion:string} */
    public function parameters(string $clientId, string $tokenEndpoint): array;
}
