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

/** A provider's catalog; without a service, the providers that have one (06/12). */
#[Route(path: '/catalog', method: RequestMethod::GET)]
class CatalogApi extends ModelsApi implements RequestHandlerInterface
{
    public function __construct(private ModelCatalog $catalog)
    {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $service = (string) ($query['service'] ?? '');
        if ($service === '') {
            return new JsonResponse(['providers' => $this->catalog->providers()]);
        }

        try {
            if (($query['refresh'] ?? '') === '1') {
                $this->catalog->refresh($service);
            }

            return new JsonResponse($this->catalog->list($service));
        } catch (ClientExceptionInterface) {
            throw new HttpException(message: ModelCatalogReader::UNREAD, statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        } catch (ModelCatalogException $e) {
            throw new HttpException(message: $e->reason, statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
