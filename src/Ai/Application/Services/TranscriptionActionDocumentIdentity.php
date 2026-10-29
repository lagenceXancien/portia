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
        ) . self::names($transcription));
    }

    /**
     * Renaming a voice makes the next click write a new page with the names,
     * the older one staying as it was edited (27/10).
     */
    private static function names(TranscriptionEntity $transcription): string
    {
        $names = $transcription->getMeta('speakers');
        if (!is_array($names) || $names === []) {
            return '';
        }

        ksort($names);

        return ':names:' . substr(sha1((string) json_encode($names)), 0, 12);
    }
}
