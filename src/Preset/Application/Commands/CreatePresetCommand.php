<?php

declare(strict_types=1);

namespace Preset\Application\Commands;

use Ai\Domain\ValueObjects\Model;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;
use Preset\Application\CommandHandlers\CreatePresetCommandHandler;
use Preset\Domain\ValueObjects\Color;
use Preset\Domain\ValueObjects\Description;
use Preset\Domain\ValueObjects\Image;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(CreatePresetCommandHandler::class)]
class CreatePresetCommand
{
    public Type $type;
    public Title $title;
    public ?Status $status = null;
    public ?Description $description = null;
    public ?Template $template = null;
    public ?Image $image = null;
    public ?Color $color = null;
    public ?Model $model = null;
    public ?Id $categoryId = null;
    public ?bool $lock = null;
    public ?Scope $scope = null;
    public ?WorkspaceEntity $workspace = null;
    public ?UserEntity $user = null;
    public ?Settings $settings = null;

    /**
     * Card artwork, already stored. It arrives with the rest of the form, so
     * the preset and its illustration are written in one go rather than the
     * preset first and the artwork on a second request.
     */
    public ?ImageFileEntity $previewFile = null;
    public ?AbstractFileEntity $hoverFile = null;

    public function __construct(
        string $type,
        string $title,
    ) {
        $this->type = Type::from($type);
        $this->title = new Title($title);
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
        $this->categoryId = $categoryId ? new Id($categoryId) : null;
        return $this;
    }

    public function setScope(string|Scope $scope): self
    {
        $this->scope = is_string($scope) ? Scope::from($scope) : $scope;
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
