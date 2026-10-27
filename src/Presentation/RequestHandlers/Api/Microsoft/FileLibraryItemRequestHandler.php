<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointFiling;
use Microsoft\Application\Write\SharePointFilingRefusedException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * « Ranger dans SharePoint » (AX Brain and SharePoint, lot 6): a library
 * item goes to the SharePoint folder bound to its work folder, or to the
 * bound folder the person chose. The answer is the write operation; the
 * screen follows it on GET …/writes/{id}.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the item, the folder, three access checks and the refusals
 */
#[Route(path: '/library/[uuid:item_id]/file', method: RequestMethod::POST)]
final class FileLibraryItemRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private LibraryItemAccessControl $items,
        private WorkFolderAccessControl $folders,
        private LibraryItemRepositoryInterface $library,
        private WorkFolderRepositoryInterface $workFolders,
        private SharePointFiling $filing,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'work_folder_id' => 'sometimes|nullable|uuid',
            'idempotency_key' => 'required|string|min:16|max:128',
        ]);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_READ, $actor, (string) $workspaceId);
        $item = $this->library->ofId(new Id((string) $request->getAttribute('item_id')));
        if (!$item->getWorkspace()->getId()->equals($workspaceId)) {
            throw new NotFoundException();
        }
        $this->items->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $actor, $item);
        /** @var object{work_folder_id?: ?string, idempotency_key: string} $body */
        $body = $request->getParsedBody();
        $folder = $this->folder($body->work_folder_id ?? null, $item->getWorkFolder(), $workspaceId);
        $this->folders->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $folder);
        try {
            $operation = $this->filing->file($actor, $item, $folder, $body->idempotency_key);
        } catch (SharePointFilingRefusedException $exception) {
            throw new HttpException(
                $this->sentence($exception->reason),
                StatusCode::CONFLICT,
                'work_folder_id',
                $exception,
                $exception->reason,
            );
        }

        return new JsonResponse([
            'id' => (string) $operation->getId(),
            'state' => $operation->getState()->value,
            'item_id' => $operation->getResultItemId(),
            'web_url' => $operation->getResultWebUrl(),
            'error_code' => $operation->getErrorCode(),
            'name' => $operation->getTargetName(),
        ], StatusCode::ACCEPTED, ['Cache-Control' => 'no-store']);
    }

    /** The refusal as a person reads it: one fixed sentence per code, nothing from inside. */
    private function sentence(string $reason): string
    {
        return match ($reason) {
            SharePointFilingRefusedException::FOLDER_NOT_BOUND => 'This folder is not bound to a SharePoint folder.',
            SharePointFilingRefusedException::DELEGATED_IDENTITY_REQUIRED
                => 'Link your Microsoft account in this workspace first.',
            SharePointFilingRefusedException::ITEM_HAS_NO_FILE => 'This item has no file to send yet.',
            default => 'SharePoint refused the write: check the site allows writing and your Microsoft account.',
        };
    }

    /** The folder named by the screen, else the item's own; none is a refusal the screen reads. */
    private function folder(?string $chosen, ?WorkFolderEntity $own, Id $workspaceId): WorkFolderEntity
    {
        $folder = $chosen === null || $chosen === '' ? $own : $this->workFolders->ofId(new Id($chosen));
        if ($folder === null) {
            throw new HttpException(
                'Put the item in a folder first.',
                StatusCode::CONFLICT,
                'work_folder_id',
                null,
                SharePointFilingRefusedException::ITEM_NOT_IN_FOLDER,
            );
        }
        if (!$folder->getWorkspace()->getId()->equals($workspaceId)) {
            throw new NotFoundException();
        }

        return $folder;
    }
}
