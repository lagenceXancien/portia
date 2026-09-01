<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\DownloadResponse;
use Presentation\Validation\Validator;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Documents\Templates\OutputTemplateRenderService;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/output-template-export', method: RequestMethod::POST)]
class RenderOutputTemplateRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $ac,
        private Validator $validator,
        private PresetOutputTemplateRepositoryInterface $repo,
        private OutputTemplateDataBuilder $dataBuilder,
        private OutputTemplateRenderService $renderer,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'output_template_id' => 'required|uuid',
        ]);

        if ((string) $request->getAttribute('type') !== 'documents') {
            throw new NotFoundException();
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $document = $this->readDocument((string) $request->getAttribute('id'));
        $this->ac->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $document);

        $preset = $document->getPreset();
        if (!$preset) {
            throw new HttpException(
                message: __('This document is not linked to a PromptKit template.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY
            );
        }

        $payload = $this->getPayload($request);
        $outputTemplate = $this->readOutputTemplate((string) $payload['output_template_id']);

        if (!$outputTemplate->getPreset()->getId()->equals($preset->getId())) {
            throw new HttpException(
                message: __('The selected output template does not belong to this PromptKit template.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'output_template_id'
            );
        }

        $rendered = $this->renderer->render(
            $outputTemplate,
            $this->dataBuilder->build($document),
            (string) $document->getTitle()->value
        );

        return new DownloadResponse(
            $rendered->getContent(),
            $rendered->getFilename(),
            strlen($rendered->getContent())
        );
    }

    private function getPayload(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed;
        }

        if (is_object($parsed)) {
            return json_decode(json_encode($parsed), true) ?: [];
        }

        return [];
    }

    private function readDocument(string $id): DocumentEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if ($item instanceof DocumentEntity) {
            return $item;
        }

        throw new NotFoundException();
    }

    private function readOutputTemplate(string $id): PresetOutputTemplateEntity
    {
        try {
            return $this->repo->ofId(new Id($id));
        } catch (PresetOutputTemplateNotFoundException $th) {
            throw new NotFoundException(param: 'output_template_id', previous: $th);
        }
    }
}
