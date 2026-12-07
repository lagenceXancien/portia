<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelCatalog;
use Shared\Infrastructure\Services\ModelCatalogException;
use Shared\Infrastructure\Services\ModelCatalogReader;

/** Puts a model of a provider's catalog on, adding it first if needed (06/12). */
#[Route(path: '/catalog', method: RequestMethod::POST)]
class AddFromCatalogApi extends ModelsApi implements RequestHandlerInterface
{
    public function __construct(private ModelCatalog $catalog)
    {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        try {
            $service = (string) ($body['service'] ?? '');

            return new JsonResponse($this->catalog->add($service, (string) ($body['id'] ?? '')));
        } catch (ClientExceptionInterface) {
            throw new HttpException(message: ModelCatalogReader::UNREAD, statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        } catch (ModelCatalogException $e) {
            throw new HttpException(message: $e->reason, statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
