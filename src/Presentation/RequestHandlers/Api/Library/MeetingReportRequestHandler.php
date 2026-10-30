<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\MeetingReportService;
use Ai\Application\Services\MeetingReportWriter;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The meeting's shared report (29/10): GET reads it, POST writes it once.
 * Whoever sees the meeting sees the report; writing it needs the right to
 * edit the meeting, as it is paid once for everyone.
 */
#[Route(path: '/[uuid:id]/report', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/report', method: RequestMethod::POST)]
class MeetingReportRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private MeetingReportService $reports,
        private MeetingReportWriter $writer,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $write = $request->getMethod() === RequestMethod::POST->value;

        $meeting = $this->reports->meeting((string) $request->getAttribute('id'), $workspace);
        if ($meeting === null) {
            throw new NotFoundException(param: 'id');
        }

        $this->accessControl->denyUnlessGranted(
            $write ? Permission::LIBRARY_ITEM_EDIT : Permission::LIBRARY_ITEM_READ,
            $user,
            $meeting
        );

        $report = $this->reports->find($meeting);
        $created = false;
        // A private-mode meeting leaves no shared report behind.
        if ($report === null && $write && !$meeting->isTemporary()) {
            $report = $this->writer->write($meeting, $workspace);
            $created = true;
        }

        if ($report === null) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse([
            'object' => 'meeting_report',
            'id' => $report->getId(),
            'markdown' => $this->reports->markdown($report),
            'cost' => $report->getCost(),
            // The meeting as it is now, with the first names heard.
            'transcription' => new TranscriptionResource($meeting),
        ], $created ? StatusCode::CREATED : StatusCode::OK);
    }
}
