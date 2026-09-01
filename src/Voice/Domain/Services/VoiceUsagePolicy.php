<?php

declare(strict_types=1);

namespace Voice\Domain\Services;

use Ai\Domain\ValueObjects\Visibility;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class VoiceUsagePolicy
{
    public function isGranted(
        UserEntity $user,
        VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        $visibility = $voice->getVisibility();

        if ($visibility === Visibility::PUBLIC) {
            return true;
        }

        $voiceWorkspace = $voice->getWorkspace();
        if ($voiceWorkspace === null) {
            return false;
        }

        if (
            $targetWorkspace !== null
            && !$voiceWorkspace->getId()->equals($targetWorkspace->getId())
        ) {
            return false;
        }

        if ($visibility === Visibility::PRIVATE) {
            $owner = $voice->getUser();

            return $owner !== null && $owner->getId()->equals($user->getId());
        }

        if ($visibility === Visibility::WORKSPACE) {
            return $voiceWorkspace->hasUser($user);
        }

        return false;
    }
}
