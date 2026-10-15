<?php

declare(strict_types=1);

namespace Ai\Application\Commands;

use Ai\Application\CommandHandlers\GenerateImageCommandHandler;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Preset\Domain\Entities\PresetEntity;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Handler(GenerateImageCommandHandler::class)]
class GenerateImageCommand
{
    public Id|WorkspaceEntity $workspace;
    public Id|UserEntity $user;
    public Model $model;
    public ?Title $title = null;
    public array $params = [];

    /** Set by the Agent when every input is a take it generated itself: no real person's likeness (g02). */
    public bool $syntheticFaces = false;

    /** The template this generation came from, when it came from one. */
    public ?PresetEntity $preset = null;

    /**
     * What to persist as request_params, when that differs from what the
     * provider is sent. A locked template's composed prompt goes to the
     * provider but is never written down -- see PresetRequestComposer.
     */
    public ?array $recordedParams = null;

    public function __construct(
        string|Id|WorkspaceEntity $workspace,
        string|Id|UserEntity $user,
        string $model,
    ) {
        $this->workspace = is_string($workspace) ? new Id($workspace) : $workspace;
        $this->user = is_string($user) ? new Id($user) : $user;
        $this->model = new Model($model);
    }

    public function param(string $key, mixed $value): self
    {
        $this->params[$key] = $value;
        return $this;
    }

    public function title(string|Title|null $title): self
    {
        $this->title = is_string($title) ? new Title($title) : $title;
        return $this;
    }

    public function image(UploadedFileInterface $image): self
    {
        if (!isset($this->params['images'])) {
            $this->params['images'] = [];
        }

        $this->params['images'][] = $image;
        return $this;
    }
}
