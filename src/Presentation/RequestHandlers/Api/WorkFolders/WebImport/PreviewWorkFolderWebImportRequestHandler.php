<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Ai\Application\Services\WebIngestionService;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/preview', method: RequestMethod::POST)]
final class PreviewWorkFolderWebImportRequestHandler extends WorkFolderWebImportApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WebIngestionService $ingestion,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'url' => 'required|url',
            'search' => 'string',
            'limit' => 'integer',
        ]);

        $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $payload = (array) $request->getParsedBody();

        try {
            return new JsonResponse($this->ingestion->preview((string) $payload['url'], $payload));
        } catch (WebResearchRequestException $exception) {
            throw new HttpException($exception->getMessage(), StatusCode::UNPROCESSABLE_ENTITY, previous: $exception);
        }
    }
}
