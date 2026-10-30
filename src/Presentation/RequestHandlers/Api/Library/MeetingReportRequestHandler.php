<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\MeetingReportService;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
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
use Shared\Infrastructure\CommandBus\Dispatcher;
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
        private Dispatcher $dispatcher,
        private MeetingReportService $reports,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $write = $request->getMethod() === RequestMethod::POST->value;

        $meeting = $this->meeting((string) $request->getAttribute('id'), $workspace);
        $this->accessControl->denyUnlessGranted(
            $write ? Permission::LIBRARY_ITEM_EDIT : Permission::LIBRARY_ITEM_READ,
            $user,
            $meeting
        );

        $report = $this->reports->find($meeting);
        $created = false;
        if ($report === null && $write) {
            // A private-mode meeting leaves no shared report behind.
            if ($meeting->isTemporary()) {
                throw new NotFoundException(param: 'id');
            }

            $report = $this->reports->create($meeting, $workspace);
            $created = true;
        }

        if ($report === null) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse($this->body($report, $meeting), $created ? StatusCode::CREATED : StatusCode::OK);
    }

    private function body(DocumentEntity $report, TranscriptionEntity $meeting): array
    {
        return [
            'object' => 'meeting_report',
            'id' => $report->getId(),
            'markdown' => $this->reports->markdown($report),
            'cost' => $report->getCost(),
            // The meeting as it is now, with the first names heard (lot 2).
            'transcription' => new TranscriptionResource($meeting),
        ];
    }

    private function meeting(string $id, WorkspaceEntity $workspace): TranscriptionEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        if (!$item instanceof TranscriptionEntity || !$item->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'id');
        }

        return $item;
    }
}
