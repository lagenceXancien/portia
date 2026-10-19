<?php

declare(strict_types=1);

namespace Category\Application\Commands;

use Category\Application\CommandHandlers\CountCategoriesCommandHandler;
use InvalidArgumentException;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(CountCategoriesCommandHandler::class)]
class CountCategoriesCommand
{
    /** Search terms/query */
    public ?string $query = null;

    public ?string $target = null;

    public function setTarget(string $target): void
    {
        if (!in_array($target, ['promptkit', 'assistants'], true)) {
            throw new InvalidArgumentException('Invalid category target.');
        }

        $this->target = $target;
    }
}
