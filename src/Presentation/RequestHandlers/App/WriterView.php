<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Dataset\Application\Services\AccessibleDataUnitResolver;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Resources\Api\DocumentResource;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Resources\Api\PresetResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Placeholder\PlaceholderFactory;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/writer/[uuid:id]?', method: RequestMethod::GET)]
class WriterView  extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ParserService $parser,
        private PlaceholderFactory $factory,
        private LibraryItemAccessControl $ac,
        private PresetAccessControl $presetAccess,
        private AccessibleDataUnitResolver $sourceResolver,

        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = false
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        $id = $request->getAttribute('id');
        $preset = null;
        $doc = null;
        $selectedSourceId = null;

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var \Workspace\Domain\Entities\WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class);

        $data = [];
        $data['placeholders'] = [];

        if (!$id) {
            return new ViewResponse(
                '/templates/app/writer.twig',
                $data
            );
        }

        // First check if the ID belongs to a document
        $cmd = new ReadLibraryItemCommand($id);

        try {
            $doc = $this->dispatcher->dispatch($cmd);

            if (
                !($doc instanceof DocumentEntity)
                || !$this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $doc)
            ) {
                return new RedirectResponse('/app/writer');
            }

            $preset = $doc->getPreset();
            if ($preset && !$this->presetAccess->isGranted(Permission::PRESET_USE, $user, $preset)) {
                $preset = null;
            }

            $data['document'] = new DocumentResource($doc);
            $selectedSourceId = $doc->getRequestParams()->source_id ?? null;
        } catch (LibraryItemNotFoundException $th) {
            // Document not found, we'll check if it's a preset
        }

        if (!$doc) {
            $cmd = new ReadPresetCommand($id);

            try {
                /** @var PresetEntity $preset */
                $preset = $this->dispatcher->dispatch($cmd);
            } catch (PresetNotFoundException $th) {
                // Neither document nor preset found
                return new RedirectResponse('/app/writer');
            }

            if (!$this->presetAccess->isGranted(Permission::PRESET_USE, $user, $preset)) {
                return new RedirectResponse('/app/presets');
            }
        }

        if ($preset) {
            $templateValue = trim((string) $preset->getTemplate()->value);
            $titleValue = trim($preset->getTitle()->value);

            if (!$doc && ($titleValue === '' || $templateValue === '')) {
                return new RedirectResponse('/app/presets');
            }

            $data['preset'] = new PresetResource($preset);
            $data['can_edit_preset'] = $this->presetAccess->isGranted(
                Permission::PRESET_EDIT,
                $user,
                $preset
            );

            if ($templateValue !== '') {
                $data['placeholders'] = $this->parser->parse(
                    $preset->getTemplate()->value
                );
            }

            $selectedSourceId ??= $user->getPreferences()->getTemplateSourceDefault(
                (string) $workspace->getId()->getValue(),
                (string) $preset->getId()->getValue(),
            );

            $source = $this->sourceResolver->resolve(
                is_string($selectedSourceId) ? $selectedSourceId : null,
                $workspace,
                $user
            );

            if ($source instanceof FileUnitEntity) {
                $data['selected_source'] = new FileUnitResource($source, ['user']);
            } elseif ($source instanceof LinkUnitEntity) {
                $data['selected_source'] = new LinkUnitResource($source, ['user']);
            }
        }

        return new ViewResponse(
            '/templates/app/writer.twig',
            $data
        );
    }
}
