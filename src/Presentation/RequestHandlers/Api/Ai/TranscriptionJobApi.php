<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\BackgroundJobs;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/**
 * Where the page asks after a meeting sent to TranscriptionsApi (04/12):
 * 202 while it is transcribed, the transcription once done, the error the
 * upload would have had otherwise.
 */
#[Route(path: '/transcriptions/jobs/[uuid:id]', method: RequestMethod::GET)]
class TranscriptionJobApi extends AiServicesApi implements RequestHandlerInterface
{
    public function __construct(
        private BackgroundJobs $jobs,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $jobId = (string) $request->getAttribute('id');

        $job = $this->jobs->read($jobId, TranscriptionsApi::JOB, (string) $user->getId());
        if ($job === null) {
            throw new NotFoundException(param: 'id');
        }

        if ($job['status'] !== 'done') {
            return new JsonResponse(
                ['object' => 'transcription_job', 'id' => $jobId, 'status' => $job['status']],
                StatusCode::ACCEPTED,
            );
        }

        $transcription = $this->dispatcher->dispatch(new ReadLibraryItemCommand((string) $job['result']));
        if (!$transcription instanceof TranscriptionEntity) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse(new TranscriptionResource($transcription), StatusCode::CREATED);
    }
}
