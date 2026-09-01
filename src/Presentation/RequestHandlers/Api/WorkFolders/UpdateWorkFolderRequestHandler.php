<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'string',
            'summary' => 'string',
            'status' => 'string|in:active,archived',
            'website' => 'sometimes|nullable|string',
            'industry' => 'sometimes|nullable|string',
            'primary_need' => 'sometimes|nullable|string',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'name')) {
            $folder->setName($payload->name ?: $folder->getName());
        }

        if (property_exists($payload, 'summary')) {
            $folder->setSummary($payload->summary ?: null);
        }

        if (property_exists($payload, 'status') && $payload->status) {
            $folder->setStatus(WorkFolderStatus::from($payload->status));
        }

        if (property_exists($payload, 'website')) {
            $folder->setClientWebsite($payload->website ?: null);
        }

        if (property_exists($payload, 'industry')) {
            $folder->setClientIndustry($payload->industry ?: null);
        }

        if (property_exists($payload, 'primary_need')) {
            $folder->setClientPrimaryNeed($payload->primary_need ?: null);
        }

        $this->folders->flush();

        return new JsonResponse(new WorkFolderResource($folder));
    }
}
