<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/**
 * A tool whose call changes which tools the message offers (15/10: connected
 * apps' actions loaded on demand). After it runs, the chat lists the tools again.
 */
interface ToolListChangingInterface extends ToolInterface
{
}
