<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Links;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\ValidatesWorkFolderLinkTarget;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkFolderLinkResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Exceptions\WorkFolderLinkNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderLinkRequestHandler extends WorkFolderLinksApi implements RequestHandlerInterface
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
            'type' => 'string|in:library_item,conversation,source,assistant,file',
            'resource_id' => 'uuid',
            'title' => 'string',
            'metadata' => 'array',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);

        try {
            $link = $this->links->ofId(new Id((string) $request->getAttribute('id')));
        } catch (WorkFolderLinkNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$link->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'id');
        }

        $payload = (object) $request->getParsedBody();

        $type = property_exists($payload, 'type') && $payload->type
            ? WorkFolderLinkType::from($payload->type)
            : $link->getType();
        $resourceId = property_exists($payload, 'resource_id') && $payload->resource_id
            ? new Id($payload->resource_id)
            : $link->getResourceId();
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $this->assertLinkTargetBelongsToWorkspace(
            $type,
            $resourceId,
            $folder->getWorkspace(),
            $user,
            $this->libraryItems,
            $this->dataUnits,
            $this->assistants
        );

        if (property_exists($payload, 'type') && $payload->type) {
            $link->setType($type);
        }

        if (property_exists($payload, 'resource_id') && $payload->resource_id) {
            $link->setResourceId($resourceId);
        }

        if (property_exists($payload, 'title')) {
            $link->setTitle($payload->title ?: null);
        }

        if (property_exists($payload, 'metadata')) {
            $link->setMetadata($this->linkMetadataFromPayload($payload));
        }

        $this->links->flush();

        return new JsonResponse(new WorkFolderLinkResource($link));
    }
}
