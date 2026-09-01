<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Exceptions\WebMonitorNotFoundException;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:monitor_id]', method: RequestMethod::PATCH)]
final class UpdateWorkFolderWebMonitorRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WebMonitorRepositoryInterface $monitors,
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'string',
            'frequency_minutes' => 'integer',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        try {
            $monitor = $this->monitors->ofId(new Id((string) $request->getAttribute('monitor_id')));
        } catch (WebMonitorNotFoundException $exception) {
            throw new NotFoundException(param: 'monitor_id', previous: $exception);
        }

        if (!$monitor->getFolder()?->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'monitor_id');
        }

        $payload = (array) $request->getParsedBody();
        if (array_key_exists('frequency_minutes', $payload)) {
            $monitor->setFrequencyMinutes((int) $payload['frequency_minutes']);
        }

        if (array_key_exists('status', $payload)) {
            match ((string) $payload['status']) {
                WebMonitorEntity::STATUS_ACTIVE => $monitor->activate(),
                WebMonitorEntity::STATUS_PAUSED => $monitor->pause(),
                default => throw new ValidationException('Invalid monitor status.', 'status'),
            };
        }

        $this->monitors->flush();

        return new JsonResponse($this->monitorPayload($monitor));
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
            'last_checked_at' => $monitor->getLastCheckedAt()?->getTimestamp(),
            'next_check_at' => $monitor->getNextCheckAt()->getTimestamp(),
            'metadata' => $monitor->getMetadata() ?? [],
        ];
    }
}
