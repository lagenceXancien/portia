<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Items;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderItemResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFolderItemsRequestHandler extends WorkFolderItemsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $params = (object) $request->getQueryParams();
        $items = $this->items->filterByFolder($folder);

        if (property_exists($params, 'limit')) {
            $items = $items->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($items->recentFirst() as $item) {
            $res->pushData(new WorkFolderItemResource($item));
        }

        return new JsonResponse($res);
    }
}
