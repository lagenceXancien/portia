<?php

declare(strict_types=1);

namespace Preset\Application\Commands;

use Ai\Domain\ValueObjects\Model;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;
use Preset\Application\CommandHandlers\UpdatePresetCommandHandler;
use Preset\Domain\ValueObjects\Color;
use Preset\Domain\ValueObjects\Description;
use Preset\Domain\ValueObjects\Image;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(UpdatePresetCommandHandler::class)]
class UpdatePresetCommand
{
    public Id $id;
    public ?Title $title = null;
    public ?Description $description = null;
    public ?Status $status = null;
    public ?Template $template = null;
    public ?Image $image = null;
    public ?Color $color = null;
    public ?Model $model = null;
    public ?Id $categoryId = null;
    public bool $removeCategory = false;
    public ?Id $before = null;
    public ?Id $after = null;
    public ?Scope $scope = null;
    public ?WorkspaceEntity $workspace = null;
    public ?UserEntity $user = null;
    public bool $updateOwner = false;
    public ?Settings $settings = null;
    public ?bool $lock = null;

    /** Distinguishes "clear the preview" from "leave it alone". */
    public bool $removePreview = false;
    public bool $removeHover = false;

    /**
     * Replacement card artwork, already stored. Set when the form carried a
     * new file, so the artwork and the rest of the update commit together.
     */
    public ?ImageFileEntity $previewFile = null;
    public ?AbstractFileEntity $hoverFile = null;

    public function __construct(string $id)
    {
        $this->id = new Id($id);
    }

    public function setTitle(string $title): self
    {
        $this->title = new Title($title);
        return $this;
    }

    public function setDescription(?string $description): self
    {
        $this->description = new Description($description);
        return $this;
    }

    public function setStatus(int $status): self
    {
        $this->status = Status::from($status);
        return $this;
    }

    public function setTemplate(?string $template): self
    {
        $this->template = new Template($template);
        return $this;
    }

    public function setImage(?string $image): self
    {
        $this->image = new Image($image);
        return $this;
    }

    public function setColor(?string $color): self
    {
        $this->color = new Color($color);
        return $this;
    }

    public function setModel(null|string|Model $model): self
    {
        $this->model = $model instanceof Model ? $model : new Model($model);
        return $this;
    }

    public function setCategoryId(?string $categoryId): self
    {
        if ($categoryId) {
            $this->categoryId = new Id($categoryId);
            return $this;
        }

        $this->removeCategory = true;
        return $this;
    }

    public function setScope(string|Scope $scope): self
    {
        $this->scope = is_string($scope) ? Scope::from($scope) : $scope;
        return $this;
    }

    public function setOwner(
        ?WorkspaceEntity $workspace,
        ?UserEntity $user,
    ): self {
        $this->workspace = $workspace;
        $this->user = $user;
        $this->updateOwner = true;
        return $this;
    }

    public function setBefore(string|Id|null $before): self
    {
        $this->before = match (true) {
            $before instanceof Id => $before,
            is_string($before) && $before !== '' => new Id($before),
            default => null,
        };
        return $this;
    }

    public function setAfter(string|Id|null $after): self
    {
        $this->after = match (true) {
            $after instanceof Id => $after,
            is_string($after) && $after !== '' => new Id($after),
            default => null,
        };
        return $this;
    }

    public function setSettings(?array $settings): self
    {
        $this->settings = new Settings($settings);
        return $this;
    }

    public function setLocked(bool $locked): self
    {
        $this->lock = $locked;
        return $this;
    }

    public function removePreview(): self
    {
        $this->removePreview = true;
        return $this;
    }

    public function removeHover(): self
    {
        $this->removeHover = true;
        return $this;
    }

    public function setPreviewFile(?ImageFileEntity $file): self
    {
        $this->previewFile = $file;
        return $this;
    }

    public function setHoverFile(?AbstractFileEntity $file): self
    {
        $this->hoverFile = $file;
        return $this;
    }
}
