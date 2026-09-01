<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Ai\Application\Services\WebIngestionService;
use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::POST)]
final class CreateWorkFolderWebMonitorRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WebMonitorRepositoryInterface $monitors,
        private WebResearchUrlGuard $urlGuard,
        private WebIngestionService $ingestion,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'url' => 'required|url',
            'title' => 'string',
            'frequency_minutes' => 'integer',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();

        try {
            $url = $this->urlGuard->assertPublicHttpUrl((string) $payload['url']);
        } catch (WebResearchRequestException $exception) {
            throw new HttpException($exception->getMessage(), StatusCode::UNPROCESSABLE_ENTITY, previous: $exception);
        }

        $monitor = new WebMonitorEntity(
            $folder->getWorkspace(),
            $user,
            $url,
            trim((string) ($payload['title'] ?? '')) ?: null,
            max(15, min((int) ($payload['frequency_minutes'] ?? 1440), 43200)),
            ['source' => 'work_folder_web_monitor'],
            $folder
        );

        $this->monitors->add($monitor);

        $initialResults = [];
        if (($payload['save_initial_source'] ?? true) !== false) {
            $initialResults = $this->ingestion->importUrls($folder, $user, [$url], [
                'origin' => 'web_monitor',
                'monitor_id' => (string) $monitor->getId(),
            ]);
        }

        $this->monitors->flush();

        return new JsonResponse([
            'monitor' => $this->monitorPayload($monitor),
            'initial_sources' => $initialResults,
        ], StatusCode::CREATED);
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
            'next_check_at' => $monitor->getNextCheckAt()->getTimestamp(),
            'metadata' => $monitor->getMetadata() ?? [],
        ];
    }
}
