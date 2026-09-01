<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\State;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;

/** Enforces the mutable states accepted by the locked upload transition. */
final class WebhookUploadStateGuard
{
    public function assertProcessable(VideoEntity $entity): void
    {
        if (
            $entity->getState() !== State::PROCESSING
            && $entity->getState() !== State::QUEUED
        ) {
            throw new HttpException(
                'Invalid state',
                StatusCode::BAD_REQUEST,
            );
        }
    }
}
