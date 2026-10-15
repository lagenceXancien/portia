<?php

declare(strict_types=1);

namespace Category\Application\Commands;

use Category\Application\CommandHandlers\CreateCategoryCommandHandler;
use Category\Domain\ValueObjects\Title;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(CreateCategoryCommandHandler::class)]
class CreateCategoryCommand
{
    public Title $title;

    /** @var list<string> */
    public array $targets;

    /** @param list<string> $targets */
    public function __construct(
        string $title,
        array $targets = ['promptkit'],
    ) {
        $this->title = new Title($title);
        $this->targets = $targets;
    }
}
