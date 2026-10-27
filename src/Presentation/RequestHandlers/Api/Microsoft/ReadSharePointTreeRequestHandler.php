<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\TreeImport\SharePointTreeAssociation;
use Microsoft\Application\TreeImport\TreeImportRefusedException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The folders of a followed library, down to a depth, for the screen
 * « Associate the folder tree » (AX Brain and SharePoint, lot 3).
 */
#[Route(path: '/drives/[uuid:drive_id]/tree', method: RequestMethod::GET)]
final class ReadSharePointTreeRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointTreeApiSupport $support,
        private SharePointTreeAssociation $association,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->support->target($request);
        try {
            $tree = $this->association->tree($target);
        } catch (TreeImportRefusedException $exception) {
            throw $this->support->refuse($exception);
        }

        return new JsonResponse([
            'drive' => [
                'id' => (string) $target->drive->getId(),
                'name' => $target->drive->getDisplayName(),
                'site_url' => $target->drive->getSite()->getWebUrl(),
            ],
        ] + $tree->toArray(), headers: ['Cache-Control' => 'no-store']);
    }
}
