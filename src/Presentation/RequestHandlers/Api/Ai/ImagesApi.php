<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\SourceParamPolicy;
use Ai\Domain\ValueObjects\Model;
use DomainException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use File\Domain\Entities\ImageFileEntity;
use File\Infrastructure\FileService;
use finfo;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\AiProviderException;
use Presentation\Exceptions\AiProviderUnreachableException;
use Presentation\Exceptions\ModelInputRefusedException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\ImageResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\ReferenceOrder;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Exceptions\InputRequirementException;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Exception\InvalidUuidStringException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Throwable;

#[Route(path: '/images', method: RequestMethod::POST)]
class ImagesApi extends AiServicesApi implements
    RequestHandlerInterface
{
    private const MAX_PROVIDER_IMAGE_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LibraryItemRepositoryInterface $library,
        private CdnInterface $cdn,
        private LibraryItemAccessControl $libraryAccess,
        private FileService $files,
        private StreamFactoryInterface $streams,
        private UploadedFileFactoryInterface $uploadedFiles,
        private PresetAccessControl $presets,
        private PresetRequestComposer $composer,
        private ?\Presentation\Services\StudioFeatureGate $features = null,
        private ?\Presentation\Services\ProjectFiling $filing = null,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.StaticAccess) ReferenceOrder is built from the request, without state
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        // Closed by the plan, closed here too, not only on its page (r01).
        $this->features?->assert($ws, 'imagine');

        $this->validateRequest($request);
        // The project chosen on the Studio's page, checked before anything is generated (lot 2 of « Projets »).
        $folder = $this->filing?->folder($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new GenerateImageCommand(
            $ws,
            $user,
            (string) ($payload->model ?? ''),
        );

        foreach ($payload as $key => $value) {
            // `images` and `frames` are uploads, and arrive through
            // getUploadedFiles() below. A client echoing a stored value back
            // would otherwise land a string where a list of files is expected.
            $handledApart = ['images', 'frames', 'preset', 'work_folder_id', 'project_style'];
            if (in_array($key, [...$handledApart, 'reference_order', 'reference_order[]'], true)) {
                continue;
            }

            // Object keys, URLs and file types of a source are written by
            // resolveSource*() below, from an id it has checked. Sent by the
            // client, they would point the provider at any stored file (R-A1).
            if (SourceParamPolicy::isServerOnly($key)) {
                continue;
            }

            $cmd->param($key, $value);
        }

        // « Avec le style du projet » (lot 8 of « Projets »): its colours, tone and logo join the prompt.
        if ($this->filing !== null && is_string($cmd->params['prompt'] ?? null)) {
            $cmd->param('prompt', $this->filing->styledPrompt($request, $folder, $cmd->params['prompt']));
        }

        $this->resolveSourceImage($cmd, $payload, $ws, $user);

        // A malformed order is refused first: it says nothing about any item.
        $order = ReferenceOrder::fromPayload($payload);
        // Every library pick is checked (access, workspace) before the order
        // is: a pick the caller may not read answers 404 whatever the order says.
        $picks = $this->authorizedLibraryReferences($payload, $ws, $user);
        $uploaded = array_map($this->uploadedFileList(...), $request->getUploadedFiles());

        // Library picks and files in the order asked, or library then files
        // when the request gives none. The order is checked on counts alone,
        // so a bad one stops before any library file is read and before the
        // command reserves any credit.
        $plan = $order->plan(
            array_count_values(array_column($picks, 0)),
            array_map('count', $uploaded),
        );
        $library = $this->readLibraryReferences($picks);

        foreach ($plan as $key => $slots) {
            $references = array_map(
                static fn(array $slot): UploadedFileInterface => $slot[0] === 'library'
                    ? $library[$key][$slot[1]]
                    : $uploaded[$key][$slot[1]],
                $slots,
            );

            if ($key === 'images') {
                foreach ($references as $image) {
                    $cmd->image($image);
                }

                continue;
            }

            if (!SourceParamPolicy::isServerOnly($key)) {
                $cmd->param($key, $references);
            }
        }

        if (!empty($payload->preset)) {
            // Resolved and gated before composing: a preset the workspace may
            // not use must not get as far as contributing a prompt.
            $cmd->preset = $this->presets->denyUnlessPlanGrants(
                (string) $payload->preset,
                $ws,
                Type::IMAGE_GENERATION
            );

            try {
                ['model' => $model, 'params' => $cmd->params, 'recorded' => $cmd->recordedParams] =
                    $this->composer->compose($cmd->preset, $cmd->params, (string) $cmd->model->value);
            } catch (InputRequirementException $th) {
                throw new UnprocessableEntityException(
                    $th->describe(),
                    param: 'images',
                    previous: $th
                );
            }

            $cmd->model = new Model($model);
        }

        try {
            /** @var ImageEntity */
            $image = $this->dispatcher->dispatch($cmd);
        } catch (ApiException $th) {
            throw new AiProviderException($th);
        } catch (DomainException $th) {
            // An adapter's refusal of the request (#697): its reason, as a
            // 422. Any other DomainException is a fault and stays a 500.
            throw ModelInputRefusedException::fromAdapter($th) ?? $th;
        } catch (ClientExceptionInterface $th) {
            throw new AiProviderUnreachableException($th);
        }

        $this->filing?->file($folder, $image, $user);

        return new JsonResponse(
            new ImageResource($image)
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            // A locked template supplies its own model, so the client need
            // not -- and must not be trusted to -- name one.
            'model' => 'required_without:preset|string',
            'preset' => 'nullable|uuid',
            'source_image_id' => 'sometimes|uuid',
            'source_image_file_id' => 'sometimes|uuid',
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

        $file = $this->chosenOutputFile(
            $source,
            $payload->source_image_file_id ?? '',
            'source_image_file_id',
        );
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

    /**
     * Check every library pick (access, workspace, output file) and name the
     * upload field it goes to, without reading any file yet.
     *
     * @return list<array{string, ImageFileEntity}> [upload field, file] in the order sent
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) one refusal per way a pick cannot be read
     * @SuppressWarnings(PHPMD.NPathComplexity) same
     */
    private function authorizedLibraryReferences(
        object $payload,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        $rawIds = $payload->source_image_ids
            ?? ($payload->{'source_image_ids[]'} ?? null);
        if ($rawIds === null || $rawIds === '') {
            return [];
        }

        $rawTargets = $payload->source_image_targets
            ?? ($payload->{'source_image_targets[]'} ?? null);
        $ids = is_array($rawIds) ? array_values($rawIds) : [$rawIds];
        $targets = is_array($rawTargets) ? array_values($rawTargets) : [$rawTargets];
        // Which output of each item (#701): the n-th image of a batch, sent
        // as a reference, is that image, not the item's first. Optional; an
        // empty value is the item's main output.
        $rawFileIds = $payload->source_image_file_ids
            ?? ($payload->{'source_image_file_ids[]'} ?? null);
        $fileIds = $rawFileIds === null
            ? []
            : (is_array($rawFileIds) ? array_values($rawFileIds) : [$rawFileIds]);

        if ($ids === [] || count($ids) > 16) {
            throw new UnprocessableEntityException(
                'Between one and sixteen library image references are allowed.',
                'source_image_ids',
            );
        }

        if (count($ids) !== count($targets)) {
            throw new UnprocessableEntityException(
                'Every library image reference must name its target.',
                'source_image_targets',
            );
        }

        if ($fileIds !== [] && count($fileIds) !== count($ids)) {
            throw new UnprocessableEntityException(
                'Every library image reference must name its file, or none may.',
                'source_image_file_ids',
            );
        }

        $resolved = [];
        foreach ($ids as $index => $value) {
            $source = $this->authorizedLibraryImage(
                is_scalar($value) ? trim((string) $value) : '',
                $workspace,
                $user,
                'source_image_ids',
            );
            $field = $this->referenceTargetField($targets[$index]);
            $file = $this->chosenOutputFile(
                $source,
                $fileIds[$index] ?? '',
                'source_image_file_ids',
            );

            if (!$file instanceof ImageFileEntity) {
                throw new UnprocessableEntityException(
                    'A selected library image does not have an output file.',
                    'source_image_ids',
                );
            }

            $resolved[] = [$field, $file];
        }

        return $resolved;
    }

    /**
     * Read the picks into the same uploaded-file fields used by a local file.
     * This keeps provider routing in one place: `images` and each
     * `media_<key>` continue through the existing, MIME-checked upload path.
     *
     * @param list<array{string, ImageFileEntity}> $picks
     * @return array<string, list<UploadedFileInterface>>
     */
    private function readLibraryReferences(array $picks): array
    {
        $images = [];
        foreach ($picks as [$field, $file]) {
            $images[$field][] = $this->providerImage($file);
        }

        return $images;
    }

    /** The output the person chose (an id among the item's files), or its main one. */
    private function chosenOutputFile(ImageEntity $source, mixed $fileId, string $param): ?ImageFileEntity
    {
        $fileId = is_scalar($fileId) ? trim((string) $fileId) : '';
        if ($fileId === '') {
            return $source->getOutputFile();
        }

        foreach ($source->getOutputFiles() as $candidate) {
            if ((string) $candidate->getId() === $fileId) {
                return $candidate;
            }
        }

        throw new NotFoundException(param: $param);
    }

    private function authorizedLibraryImage(
        string $sourceId,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $param,
    ): ImageEntity {
        if ($sourceId === '') {
            throw new NotFoundException(param: $param);
        }

        try {
            $id = new Id($sourceId);
        } catch (InvalidUuidStringException) {
            throw new NotFoundException(param: $param);
        }

        try {
            $source = $this->library->ofId($id);
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: $param);
        }

        if (!$source instanceof ImageEntity) {
            throw new NotFoundException(param: $param);
        }

        try {
            $this->libraryAccess->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $source,
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: $param);
        }

        if (!$source->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: $param);
        }

        return $source;
    }

    private function referenceTargetField(mixed $value): string
    {
        $target = is_scalar($value) ? trim((string) $value) : '';
        if ($target === 'images') {
            return 'images';
        }

        if (preg_match('/^media:([a-zA-Z0-9_-]+)$/D', $target, $matches) === 1) {
            return 'media_' . $matches[1];
        }

        throw new UnprocessableEntityException(
            'A library image reference target is invalid.',
            'source_image_targets',
        );
    }

    private function providerImage(ImageFileEntity $file): UploadedFileInterface
    {
        $declaredSize = $file->getSize()->value;
        if ($declaredSize < 1 || $declaredSize > self::MAX_PROVIDER_IMAGE_BYTES) {
            throw new UnprocessableEntityException(
                'A selected library image is empty or too large.',
                'source_image_ids',
            );
        }

        try {
            $contents = $this->files->getFileContents($file);
        } catch (Throwable $error) {
            throw new UnprocessableEntityException(
                'A selected library image could not be read.',
                'source_image_ids',
                $error,
            );
        }

        $size = strlen($contents);
        if ($size < 1 || $size > self::MAX_PROVIDER_IMAGE_BYTES) {
            throw new UnprocessableEntityException(
                'A selected library image is empty or too large.',
                'source_image_ids',
            );
        }

        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents));
        $extension = match ($mime) {
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new UnprocessableEntityException(
                'A selected library image is not supported.',
                'source_image_ids',
            ),
        };

        return $this->uploadedFiles->createUploadedFile(
            $this->streams->createStream($contents),
            $size,
            UPLOAD_ERR_OK,
            'provider-library-image.' . $extension,
            $mime,
        );
    }

    /** @return list<UploadedFileInterface> */
    private function uploadedFileList(mixed $files): array
    {
        if ($files === null || $files === []) {
            return [];
        }

        return is_array($files) ? array_values($files) : [$files];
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
