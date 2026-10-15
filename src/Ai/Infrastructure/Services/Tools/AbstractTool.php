<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;

use Override;

abstract class AbstractTool implements ToolInterface
{
    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return null;
    }
}
