<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointFiling;
use Microsoft\Application\Write\SharePointFilingDestinations;
use Microsoft\Application\Write\SharePointFilingRefusedException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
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

/**
 * « Ranger dans SharePoint » (24/11): a library item goes to the folder the
 * person chose in a connected library, as the person. The answer is the
 * write operation; the screen follows it on GET …/writes/{id}.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the item, the library, the access checks and the refusals
 */
#[Route(path: '/library/[uuid:item_id]/file', method: RequestMethod::POST)]
final class FileLibraryItemRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private LibraryItemAccessControl $items,
        private LibraryItemRepositoryInterface $library,
        private SharePointFilingDestinations $destinations,
        private SharePointFiling $filing,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'drive_id' => 'required|uuid',
            'folder_item_id' => 'required|string|min:1|max:255',
            'idempotency_key' => 'required|string|min:16|max:128',
        ]);
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->knowledge->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        $item = $this->library->ofId(new Id((string) $request->getAttribute('item_id')));
        if (!$item->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException();
        }
        $this->items->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $actor, $item);
        /** @var object{drive_id: string, folder_item_id: string, idempotency_key: string} $body */
        $body = $request->getParsedBody();
        $drive = $this->destinations->library($workspace, $actor, new Id($body->drive_id));
        try {
            if ($drive === null) {
                throw new SharePointFilingRefusedException(SharePointFilingRefusedException::LIBRARY_UNAVAILABLE);
            }
            $operation = $this->filing->file($actor, $item, $drive, $body->folder_item_id, $body->idempotency_key);
        } catch (SharePointFilingRefusedException $exception) {
            throw new HttpException(
                SharePointFilingRefusedException::messageFor($exception->reason),
                StatusCode::CONFLICT,
                'folder_item_id',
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
}
