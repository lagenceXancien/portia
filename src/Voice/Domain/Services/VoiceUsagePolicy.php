<?php

declare(strict_types=1);

namespace Voice\Domain\Services;

use Ai\Domain\ValueObjects\Visibility;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Voice\Domain\Entities\VoiceEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class VoiceUsagePolicy
{
    public function isGranted(
        UserEntity $user,
        VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        if ($user->canAdmin(AdminPermission::CONTENT_BYPASS)) {
            return true;
        }

        $visibility = $voice->getVisibility();

        $voiceWorkspace = $voice->getWorkspace();
        if ($voiceWorkspace === null && $visibility !== Visibility::PUBLIC) {
            return false;
        }

        if (
            $visibility !== Visibility::PUBLIC
            && $targetWorkspace !== null
            && $voiceWorkspace !== null
            && !$voiceWorkspace->getId()->equals($targetWorkspace->getId())
        ) {
            return false;
        }

        $owner = $voice->getUser();

        return match ($visibility) {
            Visibility::PUBLIC => true,
            Visibility::PRIVATE => $owner !== null && $owner->getId()->equals($user->getId()),
            Visibility::WORKSPACE => $voiceWorkspace?->hasUser($user) ?? false,
        };
    }
}
