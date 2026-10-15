<?php

declare(strict_types=1);

namespace Category\Application\Commands;

use Category\Application\CommandHandlers\UpdateCategoryCommandHandler;
use Category\Domain\ValueObjects\Title;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;

#[Handler(UpdateCategoryCommandHandler::class)]
class UpdateCategoryCommand
{
    public Id $id;
    public ?Title $title = null;
    public ?bool $isForPromptKit = null;
    public ?bool $isForAssistants = null;

    public function __construct(string $id)
    {
        $this->id = new Id($id);
    }

    public function setTitle(string $title): void
    {
        $this->title = new Title($title);
    }

    public function setIsForPromptKit(bool $isForPromptKit): void
    {
        $this->isForPromptKit = $isForPromptKit;
    }

    public function setIsForAssistants(bool $isForAssistants): void
    {
        $this->isForAssistants = $isForAssistants;
    }
}
