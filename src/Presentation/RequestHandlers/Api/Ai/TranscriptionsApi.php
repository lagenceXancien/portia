<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\BackgroundJobs;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Http\AfterResponse;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/transcriptions', method: RequestMethod::POST)]
class TranscriptionsApi extends AiServicesApi implements
    RequestHandlerInterface
{
    public const JOB = 'transcription';

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private BackgroundJobs $jobs,
        private AfterResponse $after,
        private EntityManagerInterface $entityManager,
        private ?\Presentation\Services\StudioFeatureGate $features = null,
        private ?\Ai\Application\Services\ModelGate $gate = null,
        private ?\Presentation\Services\ProjectFiling $filing = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        // Closed by the plan, closed here too, not only on its page (r01).
        $this->features?->assert($ws, 'transcriber');

        $this->validateRequest($request);
        // The project chosen on the Studio's page, checked before anything is generated (lot 2 of « Projets »).
        $folder = $this->filing?->folder($request);

        /** @var UploadedFileInterface */
        $file = $request->getUploadedFiles()['file'];
        $payload = (object) ($request->getParsedBody() ?: []);
        // Réunions tells the speakers apart by default (t05, 28/09).
        // Scribe v2 once the admin enables it, the OpenAI model until then (10/11).
        $model = trim((string) ($payload->model ?? ''))
            ?: ($this->gate?->firstUsable(...\Ai\Application\Services\AudioTranscriptionService::MEETING_MODELS)->value
                ?? \Ai\Infrastructure\Services\OpenAi\TranscriptionService::DIARIZE);

        $cmd = new GenerateTranscriptionCommand(
            $ws,
            $user,
            $file,
            $model,
        );

        // A meeting takes minutes to transcribe, longer than a front proxy
        // waits (100 s at Cloudflare, 04/12): the page gets a job at once and
        // asks TranscriptionJobApi until it ends. Once received, the meeting
        // is transcribed and kept even if the tab closes meanwhile (t05).
        $job = $this->jobs->start(self::JOB, (string) $user->getId());
        $this->after->defer(function () use ($cmd, $job, $folder, $user): void {
            try {
                /** @var TranscriptionEntity */
                $transcription = $this->dispatcher->dispatch($cmd);
                $this->filing?->file($folder, $transcription, $user);
                $this->entityManager->flush();
                $this->jobs->done($job, (string) $transcription->getId());
            } catch (Throwable $error) {
                $this->entityManager->clear();
                $this->jobs->fail($job, $this->failure($error));
            }
        });

        return new JsonResponse(
            ['object' => 'transcription_job', 'id' => $job, 'status' => 'pending'],
            StatusCode::ACCEPTED,
        );
    }

    private function failure(Throwable $error): HttpException
    {
        return match (true) {
            $error instanceof InsufficientCreditsException => new HttpException(
                message: 'Insufficient credits to perform this operation.',
                statusCode: StatusCode::FORBIDDEN,
                previous: $error,
                errorCode: 'insufficient_credits',
            ),
            $error instanceof ModelNotAccessibleException => new HttpException(
                message: 'The selected transcription model is not available.',
                statusCode: StatusCode::FORBIDDEN,
                previous: $error,
                errorCode: 'model_not_accessible',
            ),
            $error instanceof UploadValidationException => new HttpException(
                message: 'The uploaded audio file is invalid.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'file',
                previous: $error,
                errorCode: 'upload_invalid',
            ),
            $error instanceof ApiException => $this->refused($error),
            $error instanceof HttpException => $error,
            default => $this->unexpected($error),
        };
    }

    /** The provider's own reason kept in the log (16/12): the page says the file could not be read, not why. */
    private function refused(ApiException $error): HttpException
    {
        $this->logger?->warning('Meeting transcription refused by the provider', ['reason' => $error->getMessage()]);

        return new HttpException(
            'The audio file could not be decoded or its format is not supported.',
            StatusCode::UNPROCESSABLE_ENTITY,
            param: 'file',
            previous: $error,
        );
    }

    private function unexpected(Throwable $error): HttpException
    {
        $this->logger?->error('Meeting transcription failed', ['exception' => $error]);

        return $this->jobs->unexpected();
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'file' => 'required|uploaded_file',
            'model' => 'sometimes|nullable|string',
        ]);
    }
}
