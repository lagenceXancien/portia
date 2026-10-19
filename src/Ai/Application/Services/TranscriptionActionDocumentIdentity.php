<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use User\Domain\Entities\UserEntity;

final class TranscriptionActionDocumentIdentity
{
    public function forAction(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        UserEntity $user,
    ): ExternalId {
        return new ExternalId(sprintf(
            'editor:transcription:%s:action:%s:user:%s',
            $transcription->getId(),
            $action->value,
            $user->getId()
        ));
    }
}
