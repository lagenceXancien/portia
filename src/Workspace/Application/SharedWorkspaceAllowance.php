<?php

declare(strict_types=1);

namespace Workspace\Application;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * How many more shared workspaces a person may own (12/11).
 *
 * The right comes from the plan of their personal workspace (« shared_workspaces »); each shared
 * workspace then takes its own plan. A limit an administrator set on the person stays the
 * exception and wins. The site's limit on owned workspaces still caps everything.
 */
final class SharedWorkspaceAllowance
{
    /** @return null|int null = no limit */
    public static function left(UserEntity $user, null|string|int $siteCap = null): ?int
    {
        $owned = iterator_to_array($user->getOwnedWorkspaces(), false);

        // An administrator's limit on this person: counted over every workspace they own, as before.
        $personCap = $user->getWorkspaceCap()->value;
        if ($personCap !== null && $personCap > 0) {
            return max(0, $personCap - count($owned));
        }

        $limits = [];
        $site = $siteCap === null || $siteCap === '' ? null : (int) $siteCap;
        if ($site !== null) {
            $limits[] = $site - count($owned);
        }

        // An administrator whose role lifts the plan limits (decision of 24/11: a right of its own,
        // not every back-office access).
        if (!$user->canAdmin(AdminPermission::LIMITS_BYPASS)) {
            $plan = self::planLimit($owned);
            if ($plan !== null) {
                $shared = count(array_filter($owned, static fn (WorkspaceEntity $ws): bool => $ws->isShared()));
                $limits[] = $plan - $shared;
            }
        }

        return $limits === [] ? null : max(0, min($limits));
    }

    /**
     * The plan of the personal workspace: its number, null = no limit; none without a plan.
     * A person with no personal workspace (accounts older than the kinds) is not held to it.
     *
     * @param list<WorkspaceEntity> $owned
     */
    private static function planLimit(array $owned): ?int
    {
        foreach ($owned as $workspace) {
            if ($workspace->isPersonal()) {
                $config = $workspace->getSubscription()?->getPlan()->getConfig();

                return $config === null ? 0 : $config->sharedWorkspaces;
            }
        }

        return null;
    }
}
