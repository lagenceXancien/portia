<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\Tools\ToolExecutionContext;

interface ContextToolInterface
{
    public function callInContext(ToolExecutionContext $context, array $arguments): CallResponse;
}
