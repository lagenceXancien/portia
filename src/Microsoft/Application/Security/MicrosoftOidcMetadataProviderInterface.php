<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

interface MicrosoftOidcMetadataProviderInterface
{
    public function get(bool $forceRefresh = false): MicrosoftOidcMetadata;
}
