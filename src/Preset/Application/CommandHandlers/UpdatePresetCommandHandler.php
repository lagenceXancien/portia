<?php

declare(strict_types=1);

namespace Preset\Application\CommandHandlers;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Repositories\CategoryRepositoryInterface;
use Category\Domain\Target;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Events\PresetUpdatedEvent;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Exceptions\TemplateExistsException;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Psr\EventDispatcher\EventDispatcherInterface;

class UpdatePresetCommandHandler
{
    public function __construct(
        private PresetRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
        private CategoryRepositoryInterface $categories
    ) {
    }

    /**
     * @throws PresetNotFoundException
     * @throws TemplateExistsException
     */
    public function handle(UpdatePresetCommand $cmd): PresetEntity
    {
        $preset = $this->repo->ofId($cmd->id);

        if ($cmd->categoryId) {
            $category = $this->categories->ofId($cmd->categoryId);

            if (!$category->supports(Target::PROMPTKIT)) {
                throw new CategoryNotAvailableForTargetException(
                    Target::PROMPTKIT
                );
            }

            $preset->setCategory($category);
        } elseif ($cmd->removeCategory === true) {
            $preset->setCategory(null);
        }

        if ($cmd->title) {
            $preset->setTitle($cmd->title);
        }

        if ($cmd->description) {
            $preset->setDescription($cmd->description);
        }

        if ($cmd->status) {
            $preset->setStatus($cmd->status);
        }

        if ($cmd->template) {
            $preset->setTemplate($cmd->template);
        }

        if ($cmd->image) {
            $preset->setImage($cmd->image);
        }

        if ($cmd->color) {
            $preset->setColor($cmd->color);
        }

        if ($cmd->scope) {
            $preset->setScope($cmd->scope);
        }

        if ($cmd->model) {
            $preset->setModel($cmd->model);
        }

        if ($cmd->settings !== null) {
            $preset->setSettings($cmd->settings);
        }

        if ($cmd->updateOwner) {
            $preset->setOwner($cmd->workspace, $cmd->user);
        }

        if ($cmd->lock !== null) {
            $preset->setLocked($cmd->lock);
        }

        if ($cmd->removePreview) {
            $preset->setPreviewFile(null);
        }

        if ($cmd->removeHover) {
            $preset->setHoverFile(null);
        }

        // After the removals: a slot the admin refilled in the same save ends
        // up holding the replacement, not empty.
        if ($cmd->previewFile) {
            $preset->setPreviewFile($cmd->previewFile);
        }

        if ($cmd->hoverFile) {
            $preset->setHoverFile($cmd->hoverFile);
        }

        // Writer prompts stay unique within the system catalog; image/video
        // templates and personal or workspace PromptKit templates may reuse one.
        if (
            !$preset->getType()->isTemplate()
            && $preset->getScope() === Scope::SYSTEM
        ) {
            $otherPreset = $this->repo->ofTemplate($preset->getTemplate());

            if (
                $otherPreset
                && !$otherPreset->getId()->equals($preset->getId())
            ) {
                throw new TemplateExistsException($preset->getTemplate());
            }
        }

        if ($cmd->after || $cmd->before) {
            $after = $cmd->after ? $this->repo->ofId($cmd->after) : null;
            $before = $cmd->before ? $this->repo->ofId($cmd->before) : null;
            $preset->placeBetween($after, $before);
        }

        // Dispatch the preset updated event
        $event = new PresetUpdatedEvent($preset);
        $this->dispatcher->dispatch($event);

        return $preset;
    }
}
