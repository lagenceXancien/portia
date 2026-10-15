<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use File\Domain\Entities\ImageFileEntity;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\ImageResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/images', method: RequestMethod::POST)]
class ImagesApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $library,
        private CdnInterface $cdn,
        private LibraryItemAccessControl $libraryAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new GenerateImageCommand(
            $ws,
            $user,
            $payload->model,
        );

        foreach ($payload as $key => $value) {
            $cmd->param($key, $value);
        }

        $this->resolveSourceImage($cmd, $payload, $ws, $user);

        foreach ($request->getUploadedFiles()['images'] ?? [] as $image) {
            $cmd->image($image);
        }

        foreach ($request->getUploadedFiles() as $key => $files) {
            if ($key === 'images') {
                continue;
            }

            $cmd->param($key, is_array($files) ? array_values($files) : [$files]);
        }

        try {
            /** @var ImageEntity */
            $image = $this->dispatcher->dispatch($cmd);
        } catch (ApiException $th) {
            throw new UnprocessableEntityException(
                $th->getMessage(),
                previous: $th
            );
        }

        return new JsonResponse(
            new ImageResource($image)
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'model' => 'required|string',
            'source_image_id' => 'sometimes|uuid',
        ]);
    }

    private function resolveSourceImage(
        GenerateImageCommand $cmd,
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceImageId = trim((string) ($payload->source_image_id ?? ''));
        if ($sourceImageId === '') {
            return;
        }

        try {
            $source = $this->library->ofId(new Id($sourceImageId));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'source_image_id');
        }

        if (!$source instanceof ImageEntity) {
            throw new NotFoundException(param: 'source_image_id');
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'source_image_id');
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'source_image_id');
        }

        $file = $source->getOutputFile();
        if (!$file instanceof ImageFileEntity) {
            throw new UnprocessableEntityException(
                'Source image does not have an editable output file.',
                'source_image_id'
            );
        }

        $url = $file->getUrl()->value;
        if ($file->getStorage()->value === $this->cdn->getAdapterLookupKey()) {
            $url = $this->cdn->getTemporaryUrl($file->getObjectKey()->value, 3600);
            $cmd->param('source_image_object_key', $file->getObjectKey()->value);
            $cmd->param('source_image_filename', basename($file->getObjectKey()->value));
            $cmd->param('source_image_content_type', $this->imageContentType($file->getExtension()));
        }

        if (!$url) {
            throw new UnprocessableEntityException(
                'Source image URL could not be resolved.',
                'source_image_id'
            );
        }

        $cmd->param('source_image_url', $url);
        $cmd->param(
            'source_image_target',
            trim((string) ($payload->source_image_target ?? 'images')) ?: 'images'
        );
    }

    private function imageContentType(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/png',
        };
    }
}
