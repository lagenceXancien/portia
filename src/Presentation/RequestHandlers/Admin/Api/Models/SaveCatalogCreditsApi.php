<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelCatalogPrices;

/** The credits a dollar buys, which prices the text models added from a catalog (06/12). */
#[Route(path: '/catalog/credits', method: RequestMethod::POST)]
class SaveCatalogCreditsApi extends ModelsApi implements RequestHandlerInterface
{
    public function __construct(private ModelCatalogPrices $prices)
    {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $value = ((array) $request->getParsedBody())['credits_per_usd'] ?? null;
        $this->prices->saveCreditsPerUsd(is_numeric($value) ? (float) $value : null);

        return new EmptyResponse();
    }
}
