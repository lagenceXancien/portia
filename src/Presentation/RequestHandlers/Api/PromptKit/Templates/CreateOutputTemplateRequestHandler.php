<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\PresetOutputTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Presentation\Validation\ValidationException;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Uploads\OutputTemplateUploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/output-templates', method: RequestMethod::POST)]
class CreateOutputTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private Validator $validator,
        private PresetOutputTemplateRepositoryInterface $repo,
        private EntityManagerInterface $em,
        private CdnInterface $cdn,
        private OutputTemplateUploadPolicy $uploads,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $preset = $this->readPreset((string) $request->getAttribute('id'));
        $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $preset);

        /** @var UploadedFileInterface $uploadedFile */
        $uploadedFile = $request->getUploadedFiles()['file'];

        // The type is proven by the content: the client decides neither the
        // stored extension nor the media type.
        try {
            $upload = $this->uploads->validate($uploadedFile);
        } catch (UploadValidationException $exception) {
            throw new ValidationException($exception->getMessage(), 'file', previous: $exception);
        }

        $extension = $upload->extension;
        $contents = $upload->contents;
        $objectKey = ltrim($this->cdn->generatePath($extension, $workspace, $user), '/');
        $cdnPath = '/' . $objectKey;
        $this->cdn->write($cdnPath, $contents);

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size($upload->size)
        );

        $payload = (array) $request->getParsedBody();
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            $title = trim(pathinfo((string) $uploadedFile->getClientFilename(), PATHINFO_FILENAME));
        }

        if ($title === '') {
            $title = 'PromptKit output template';
        }

        $template = new PresetOutputTemplateEntity(
            $preset,
            $file,
            $title,
            $extension
        );

        $makeDefault = filter_var($payload['is_default'] ?? false, FILTER_VALIDATE_BOOL);
        if ($makeDefault || !$preset->getDefaultOutputTemplate()) {
            $template->setDefault(true);
            $preset->setDefaultOutputTemplate($template);
        } else {
            $preset->addOutputTemplate($template);
        }

        try {
            $this->em->persist($file);
            $this->repo->add($template);
            $this->em->flush();
        } catch (Throwable $th) {
            try {
                $this->cdn->delete($cdnPath);
            } catch (Throwable) {
                // Best effort rollback; keep the original persistence error.
            }

            throw $th;
        }

        return new JsonResponse(
            new PresetOutputTemplateResource($template),
            StatusCode::CREATED
        );
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'file' => 'required|uploaded_file|mimes:docx,xlsx,html,pptx',
            'title' => 'nullable|string|max:255',
            'is_default' => 'nullable|boolean',
        ]);
    }

    private function readPreset(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
    }
}
