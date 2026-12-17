<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\MeetingPassages;
use Ai\Application\Services\MeetingReportService;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** One takes back one's own marker; removing another's takes the right to edit the meeting. */
#[Route(path: '/library/transcriptions/[uuid:id]/passages/remove', method: RequestMethod::POST)]
class RemoveMeetingPassageRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $access,
        private MeetingReportService $reports,
        private MeetingPassages $passages,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $meeting = $this->reports->meeting((string) $request->getAttribute('id'), $workspace);
        if ($meeting === null) {
            throw new NotFoundException(param: 'id');
        }
        $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_COMMENT, $user, $meeting);

        $passage = (string) (((array) $request->getParsedBody())['id'] ?? '');
        foreach ($this->passages->forMeeting($meeting) as $marker) {
            if (($marker['id'] ?? null) !== $passage) {
                continue;
            }
            $own = ($marker['author_id'] ?? null) === (string) $user->getId();
            if (!$own && !$this->access->isGranted(Permission::LIBRARY_ITEM_EDIT, $user, $meeting)) {
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }

            return new JsonResponse(['object' => 'list', 'data' => $this->passages->remove($meeting, $passage)]);
        }

        throw new NotFoundException(param: 'id');
    }
}
