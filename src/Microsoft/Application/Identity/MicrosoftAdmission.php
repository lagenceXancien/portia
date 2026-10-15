<?php

declare(strict_types=1);

namespace Microsoft\Application\Identity;

use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;

final readonly class MicrosoftAdmission
{
    public function __construct(
        public UserEntity $user,
        public MicrosoftWorkspaceIdentityEntity $identity,
        public WorkspaceMembershipEntity $membership,
    ) {
    }
}
