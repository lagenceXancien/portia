<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\MeetingPassages;
use Ai\Application\Services\MeetingReportService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A marker or a comment on a passage of a meeting, by whoever may comment on it. */
#[Route(path: '/library/transcriptions/[uuid:id]/passages', method: RequestMethod::POST)]
class MeetingPassagesRequestHandler extends Api implements RequestHandlerInterface
{
    private const MAX_CHARS = 2000;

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

        $body = (array) $request->getParsedBody();
        $type = (string) ($body['type'] ?? '');
        $text = mb_substr(trim((string) ($body['text'] ?? '')), 0, self::MAX_CHARS);
        $moment = $body['t'] ?? null;

        if (!in_array($type, MeetingPassages::TYPES, true)) {
            throw new ValidationException('Invalid marker type.', 'type');
        }
        if (!is_numeric($moment) || (float) $moment < 0) {
            throw new ValidationException('Invalid moment.', 't');
        }
        if ($type === 'comment' && $text === '') {
            throw new ValidationException('A comment needs its text.', 'text');
        }

        return new JsonResponse([
            'object' => 'list',
            'data' => $this->passages->add($meeting, $user, $type, (float) $moment, $text),
        ]);
    }
}
