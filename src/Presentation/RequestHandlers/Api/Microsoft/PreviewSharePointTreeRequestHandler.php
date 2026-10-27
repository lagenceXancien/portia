<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\TreeImport\SharePointTreeAssociation;
use Microsoft\Application\TreeImport\TreeImportMode;
use Microsoft\Application\TreeImport\TreeImportRefusedException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The preview of the tree association: what would be created, what
 * exists, what is a problem. Nothing is written.
 */
#[Route(path: '/drives/[uuid:drive_id]/tree/preview', method: RequestMethod::POST)]
final class PreviewSharePointTreeRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private SharePointTreeApiSupport $support,
        private SharePointTreeAssociation $association,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->support->target($request);
        $choice = $this->support->choice($request);
        try {
            $report = $this->association->run($target, $choice, TreeImportMode::DRY_RUN);
        } catch (TreeImportRefusedException $exception) {
            throw $this->support->refuse($exception);
        }

        return new JsonResponse($report->toArray(TreeImportMode::DRY_RUN), headers: ['Cache-Control' => 'no-store']);
    }
}
