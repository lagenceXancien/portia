<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

interface MicrosoftSessionProviderInterface
{
    public function getMicrosoftSessionContext(): MicrosoftWorkspaceSessionContext;
}
