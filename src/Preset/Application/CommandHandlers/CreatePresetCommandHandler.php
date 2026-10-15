<?php

declare(strict_types=1);

namespace Preset\Application\CommandHandlers;

use Category\Application\Commands\ReadCategoryCommand;
use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Target;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Events\PresetCreatedEvent;
use Preset\Domain\Exceptions\TemplateExistsException;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\SortParameter;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

class CreatePresetCommandHandler
{
    public function __construct(
        private PresetRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
        private Dispatcher $bus
    ) {
    }

    /**
     * @throws NoHandlerFoundException
     * @throws TemplateExistsException
     */
    public function handle(CreatePresetCommand $cmd): PresetEntity
    {
        $preset = new PresetEntity($cmd->type, $cmd->title);

        if ($cmd->categoryId) {
            $command = new ReadCategoryCommand(
                (string) $cmd->categoryId->getValue()
            );

            $category = $this->bus->dispatch($command);

            if (!$category->supports(Target::PROMPTKIT)) {
                throw new CategoryNotAvailableForTargetException(
                    Target::PROMPTKIT
                );
            }

            $preset->setCategory($category);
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

        if ($preset->getScope() === Scope::SYSTEM) {
            $preset->setOwner(null, null);
        } elseif ($cmd->workspace || $cmd->user) {
            $preset->setOwner($cmd->workspace, $cmd->user);
        }

        if ($cmd->lock !== null) {
            $preset->setLocked($cmd->lock);
        }

        // Cascaded from the preset, so the objects are persisted by the same
        // flush that writes it.
        if ($cmd->previewFile) {
            $preset->setPreviewFile($cmd->previewFile);
        }

        if ($cmd->hoverFile) {
            $preset->setHoverFile($cmd->hoverFile);
        }

        $first = $this->repo->sort(SortDirection::ASC, SortParameter::POSITION)
            ->setMaxResults(new MaxResults(1))
            ->getIterator()
            ->current();

        if ($first) {
            $preset->placeBetween(null, $first);
        }

        // Writer prompts must stay unique -- the wizard resolves a preset by
        // its template. Image/video templates carry no such constraint: they
        // are addressed by id, and two of them may legitimately share phrasing.
        // Only the system catalog is held to it (imports stay idempotent);
        // personal and workspace PromptKit templates may reuse a prompt.
        if (
            !$preset->getType()->isTemplate()
            && $preset->getScope() === Scope::SYSTEM
            && $this->repo->ofTemplate($preset->getTemplate())
        ) {
            throw new TemplateExistsException($preset->getTemplate());
        }

        // Add entoty to repository
        $this->repo->add($preset);

        // Dispatch the preset created event
        $event = new PresetCreatedEvent($preset);
        $this->dispatcher->dispatch($event);

        return $preset;
    }
}
