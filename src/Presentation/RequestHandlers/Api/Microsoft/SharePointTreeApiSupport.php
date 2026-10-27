<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\StatusCode;
use InvalidArgumentException;
use Microsoft\Application\TreeImport\TreeChoice;
use Microsoft\Application\TreeImport\TreeChoiceReader;
use Microsoft\Application\TreeImport\TreeRequest;
use Microsoft\Application\TreeImport\TreeImportRefusedException;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * What the three routes of the tree association share: the owner's
 * workspace, the followed library of the request, the owner's choice,
 * and the refusals turned into answers the screen can read.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) one place for the three routes, instead of three copies
 */
final class SharePointTreeApiSupport
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private TreeChoiceReader $choices = new TreeChoiceReader(),
    ) {
    }

    public function target(ServerRequestInterface $request): TreeRequest
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $user,
            (string) $request->getAttribute('workspace_id'),
        );
        $driveId = new Id((string) $request->getAttribute('drive_id'));
        $drive = $this->drives->findForWorkspaceAndId($workspace->getId(), $driveId);
        if ($drive === null) {
            throw new NotFoundException();
        }

        return new TreeRequest($workspace, $drive, $user, $this->depth($request));
    }

    /** The owner's choice, from the body of a preview or an apply. */
    public function choice(ServerRequestInterface $request): TreeChoice
    {
        try {
            return $this->choices->read((array) ($request->getParsedBody() ?? []));
        } catch (InvalidArgumentException $exception) {
            throw new HttpException(
                'Each level is a team, a client or a project; an exception on a folder is a type or "ignore".',
                StatusCode::UNPROCESSABLE_ENTITY,
                'levels',
                $exception,
                'TREE_CHOICE_INVALID',
            );
        }
    }

    /** How many levels the screen asked for; the reader keeps it within its bounds. */
    private function depth(ServerRequestInterface $request): int
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $raw = $body['depth'] ?? $request->getQueryParams()['depth'] ?? 3;

        return is_numeric($raw) ? (int) $raw : 3;
    }

    /** The refusal as the screen reads it: a code, and a sentence that names no internals. */
    public function refuse(TreeImportRefusedException $exception): HttpException
    {
        return new HttpException(
            $exception->reason === TreeImportRefusedException::DELEGATED_IDENTITY_REQUIRED
                ? 'Link your Microsoft account in this workspace before reading the library.'
                : 'This SharePoint site is not active in the workspace.',
            StatusCode::CONFLICT,
            'drive_id',
            $exception,
            $exception->reason,
        );
    }
}
