<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;

/**
 * A tool provider that also has something to tell the model beyond its
 * tools — typically what is missing and how the person gets it.
 *
 * Kept apart from DynamicToolProviderInterface so that interface
 * stays exactly as upstream ships it.
 */
interface ToolInstructionsProviderInterface
{
    public function instructionsFor(MessageEntity $message): ?string;
}
