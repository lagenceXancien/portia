<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

/** An action that waits for a yes or a no: several may wait together, each with its own card. */
interface ApprovalToolInterface extends InteractiveToolInterface
{
}
