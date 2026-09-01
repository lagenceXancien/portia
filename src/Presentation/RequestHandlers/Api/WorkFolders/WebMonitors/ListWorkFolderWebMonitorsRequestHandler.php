<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::GET)]
final class ListWorkFolderWebMonitorsRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WebMonitorRepositoryInterface $monitors,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_READ);
        $res = new ListResource();

        foreach ($this->monitors->filterByFolder($folder) as $monitor) {
            if ($monitor instanceof WebMonitorEntity) {
                $res->pushData($this->monitorPayload($monitor));
            }
        }

        return new JsonResponse($res);
    }

    /**
     * @return array<string,mixed>
     */
    private function monitorPayload(WebMonitorEntity $monitor): array
    {
        return [
            'id' => (string) $monitor->getId(),
            'url' => $monitor->getUrl(),
            'title' => $monitor->getTitle(),
            'frequency_minutes' => $monitor->getFrequencyMinutes(),
            'status' => $monitor->getStatus(),
            'last_summary' => $monitor->getLastSummary(),
            'last_checked_at' => $monitor->getLastCheckedAt()?->getTimestamp(),
            'next_check_at' => $monitor->getNextCheckAt()->getTimestamp(),
            'metadata' => $monitor->getMetadata() ?? [],
        ];
    }
}
