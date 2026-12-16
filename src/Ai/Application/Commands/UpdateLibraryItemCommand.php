<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use ValueError;

#[Handler(UpdateLibraryItemCommandHandler::class)]
class UpdateLibraryItemCommand
{
    public Id|AbstractLibraryItemEntity $itemReference;

    public ?Title $title = null;
    public ?Content $content = null;
    public ?MemoryKind $memoryKind = null;
    public ?Visibility $visibility = null;

    /**
     * Publish to, or withdraw from, the community feed. Null leaves the
     * listing alone -- distinct from false, which un-lists.
     */
    public ?bool $community = null;
    public ?array $meta = null;
    public ?bool $isPinned = null;
    public ?bool $read = null;
    private bool $permanentRequested = false;

    public function __construct(
        string|Id|AbstractLibraryItemEntity $itemReference,
    ) {
        $this->itemReference = is_string($itemReference)
            ? new Id($itemReference)
            : $itemReference;
    }

    public function setTitle(?string $title): void
    {
        $this->title = new Title($title);
    }

    public function setContent(?string $content): void
    {
        $this->content = new Content($content);
    }

    public function setVisibility(int $visibility): void
    {
        $this->visibility = match ($visibility) {
            Visibility::PRIVATE->value => Visibility::PRIVATE,
            Visibility::WORKSPACE->value => Visibility::WORKSPACE,
            Visibility::PUBLIC->value => Visibility::PUBLIC,
            default => throw new ValueError(
                $visibility . ' is not a valid backing value for enum '
                . Visibility::class,
            ),
        };
    }

    public function addMeta(string $key, mixed $value): void
    {
        $this->meta = $this->meta ?? [];
        $this->meta[$key] = $value;
    }

    public function setPinned(bool $isPinned): void
    {
        $this->isPinned = $isPinned;
    }

    public function requestPermanent(): void
    {
        $this->permanentRequested = true;
    }

    public function isPermanentRequested(): bool
    {
        return $this->permanentRequested;
    }
}
