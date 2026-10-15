<?php

declare(strict_types=1);

namespace Dataset\Application\Commands;

use Ai\Domain\ValueObjects\Visibility;
use Assistant\Domain\Entities\AssistantEntity;
use Dataset\Application\CommandHandlers\CreateDataUnitCommandHandler;
use Dataset\Domain\ValueObjects\Url;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CreateDataUnitCommandHandler::class)]
class CreateDataUnitCommand
{
    public ?UploadedFileInterface $file = null;
    public ?Url $url = null;
    public ?Visibility $visibility = Visibility::PRIVATE;
    public ?UserEntity $user = null;

    // When set, the cost will be deducted from the workspace credits
    public ?WorkspaceEntity $workspace = null;

    public null|Id|AssistantEntity $assistant = null;

    public function __construct(
        UploadedFileInterface|Url|string $item,
    ) {
        if ($item instanceof UploadedFileInterface) {
            $this->file = $item;
        } else if ($item instanceof Url) {
            $this->url = $item;
        } else if (is_string($item)) {
            $this->url = new Url($item);
        }
    }

    public function setVisibility(int|Visibility $visibility): void
    {
        $this->visibility = $visibility instanceof Visibility
            ? $visibility : Visibility::from($visibility);
    }

    public function setAssistant(string|Id|AssistantEntity $assistant): void
    {
        $this->assistant = is_string($assistant)
            ? new Id($assistant) : $assistant;
    }
}
