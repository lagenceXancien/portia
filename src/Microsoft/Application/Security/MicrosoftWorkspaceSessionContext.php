<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use Shared\Domain\ValueObjects\Id;

final readonly class MicrosoftWorkspaceSessionContext
{
    public function __construct(
        public Id $identityId,
        public Id $workspaceId,
        public Id $connectionId,
        public int $identityAuthzVersion,
        public int $membershipAuthzVersion,
        public int $connectionAuthzVersion,
        public int $workspaceAuthzVersion,
    ) {
    }
}
