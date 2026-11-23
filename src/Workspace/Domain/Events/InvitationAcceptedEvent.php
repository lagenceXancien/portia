<?php

declare(strict_types=1);

namespace Workspace\Domain\Events;

use Access\Infrastructure\Listeners\GrantInvitedAccess;
use Easy\EventDispatcher\Attributes\Listener;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Someone joined a workspace from an invitation that promised access to a project (« Projets », 18/11). */
#[Listener(GrantInvitedAccess::class)]
final class InvitationAcceptedEvent
{
    /** @param list<array{type:string,id:string,role:string,by:string}> $access */
    public function __construct(
        public readonly WorkspaceEntity $workspace,
        public readonly UserEntity $user,
        public readonly array $access,
    ) {
    }
}
