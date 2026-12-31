<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\LibraryItemFavorites;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The personal star of the Image and Video Studios (#451).
 *
 * PUT stars, DELETE unstars; both are idempotent and answer with the item,
 * whose `is_favorite` is the caller's own. Unlike the pin (an edit of the item,
 * shared by the workspace), starring changes nothing on the item, so reading it
 * is all it takes -- in the member's current workspace.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) one route for two kinds of creations, each with its resource
 */
#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]/favorite', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/favorite', method: RequestMethod::DELETE)]
class FavoriteItemRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private LibraryItemAccessControl $access,
        private LibraryItemFavorites $favorites,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            $item = $this->items->ofId(new Id((string) $request->getAttribute('id')));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $this->denyUnlessReadableHere($user, $workspace, $item);

        if (!($item instanceof ImageEntity || $item instanceof VideoEntity)) {
            throw new UnprocessableEntityException('Only images and videos can be favorites.', 'id');
        }

        match ($request->getMethod()) {
            RequestMethod::PUT->value => $this->favorites->star($user, $item),
            default => $this->favorites->unstar($user, $item),
        };

        return new JsonResponse(
            $item instanceof ImageEntity ? new ImageResource($item) : new VideoResource($item),
            headers: ['Cache-Control' => 'no-store, private'],
        );
    }

    /** Another workspace's item, or one this member cannot read, is not found: no telling them apart. */
    private function denyUnlessReadableHere(
        UserEntity $user,
        mixed $workspace,
        AbstractLibraryItemEntity $item,
    ): void {
        if (
            !$workspace instanceof WorkspaceEntity
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'id');
        }

        $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $item);
    }
}
