<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Contacts;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderContactResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
class ListWorkFolderContactsRequestHandler extends WorkFolderContactsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContactRepositoryInterface $contacts
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $params = (object) $request->getQueryParams();
        $contacts = $this->contacts->filterByFolder($folder);

        if (property_exists($params, 'limit')) {
            $contacts = $contacts->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($contacts->recentFirst() as $contact) {
            $res->pushData(new WorkFolderContactResource($contact));
        }

        return new JsonResponse($res);
    }
}
