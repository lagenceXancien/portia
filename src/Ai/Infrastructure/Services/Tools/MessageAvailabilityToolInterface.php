<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;

/**
 * Optional contract for a tool whose availability depends on the current
 * conversation. Keeping this separate preserves the contract of existing
 * tools while ensuring unavailable capabilities are never exposed to a model.
 */
interface MessageAvailabilityToolInterface
{
    public function isAvailableFor(MessageEntity $message): bool;
}
