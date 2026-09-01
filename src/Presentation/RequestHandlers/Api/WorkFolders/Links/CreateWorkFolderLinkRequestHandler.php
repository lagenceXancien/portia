<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Links;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\ValidatesWorkFolderLinkTarget;
use Presentation\Resources\Api\WorkFolderLinkResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkFolderLinkRequestHandler extends WorkFolderLinksApi implements RequestHandlerInterface
{
    use ValidatesWorkFolderLinkTarget;

    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderLinkRepositoryInterface $links,
        private LibraryItemRepositoryInterface $libraryItems,
        private DataUnitRepositoryInterface $dataUnits,
        private AssistantRepositoryInterface $assistants
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'type' => 'required|string|in:library_item,conversation,source,assistant,file',
            'resource_id' => 'required|uuid',
            'title' => 'string',
            'metadata' => 'array',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();
        $type = WorkFolderLinkType::from($payload->type);
        $resourceId = new Id($payload->resource_id);

        $this->assertLinkTargetBelongsToWorkspace(
            $type,
            $resourceId,
            $folder->getWorkspace(),
            $user,
            $this->libraryItems,
            $this->dataUnits,
            $this->assistants
        );

        $duplicates = $this->links
            ->filterByFolder($folder)
            ->filterFolderLevel()
            ->filterByResource($type, $resourceId);
        if ($duplicates->count() > 0) {
            throw new ValidationException('This object is already linked to the work folder.', 'resource_id');
        }

        $link = new WorkFolderLinkEntity($folder, $type, $resourceId, $user);
        $link
            ->setTitle(property_exists($payload, 'title') ? ($payload->title ?: null) : null)
            ->setMetadata($this->linkMetadataFromPayload($payload));

        $this->links->add($link)->flush();

        return new JsonResponse(new WorkFolderLinkResource($link), StatusCode::CREATED);
    }
}
