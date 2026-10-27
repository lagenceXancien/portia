<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\TreeImport\SharePointTreeAssociation;
use Microsoft\Application\TreeImport\TreeImportMode;
use Microsoft\Application\TreeImport\TreeImportRefusedException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The tree association for real: the folders are created in the
 * workspace and each is bound to its SharePoint folder, without its
 * subfolders and without any copy. The screen confirms first.
 */
#[Route(path: '/drives/[uuid:drive_id]/tree/apply', method: RequestMethod::POST)]
final class ApplySharePointTreeRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public const CONFIRMATION = 'CREATE_AND_BIND';

    public function __construct(
        private SharePointTreeApiSupport $support,
        private SharePointTreeAssociation $association,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $target = $this->support->target($request);
        $body = (array) ($request->getParsedBody() ?? []);
        if (($body['confirmation'] ?? null) !== self::CONFIRMATION) {
            throw new HttpException(
                'Confirm the creation of the folders and their binding to SharePoint.',
                StatusCode::UNPROCESSABLE_ENTITY,
                'confirmation',
                null,
                'CONFIRMATION_REQUIRED',
            );
        }
        $choice = $this->support->choice($request);
        try {
            $report = $this->association->run($target, $choice, TreeImportMode::APPLY);
        } catch (TreeImportRefusedException $exception) {
            throw $this->support->refuse($exception);
        }

        return new JsonResponse($report->toArray(TreeImportMode::APPLY), headers: ['Cache-Control' => 'no-store']);
    }
}
