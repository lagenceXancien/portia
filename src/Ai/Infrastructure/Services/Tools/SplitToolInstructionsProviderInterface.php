<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;

/**
 * Optional extension of ToolInstructionsProviderInterface for providers that
 * emit both cache-stable instructions (e.g. available Agents) and volatile
 * per-turn context (e.g. current UTC clock, live mission status).
 */
interface SplitToolInstructionsProviderInterface extends ToolInstructionsProviderInterface
{
    public function splitInstructionsFor(MessageEntity $message): SystemContextSplit;
}
