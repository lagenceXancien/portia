<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Ai\Infrastructure\Services\CostCalculator;
use Ramsey\Uuid\Uuid;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateTranscriptionCommandHandler
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private CdnInterface $cdn,
        private StreamFactoryInterface $streamFactory,
        private BillingService $billing,
        private ?PrivateStorageInterface $privateStorage = null,
        private ?UploadPolicy $uploadPolicy = null,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
    ) {
    }

    public function handle(GenerateTranscriptionCommand $cmd): TranscriptionEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->billing->assertCanConsume($ws, $cmd->model);

        $upload = $this->uploadPolicy?->validate($cmd->file, UploadKind::AUDIO);
        if ($upload !== null) {
            $ext = $upload->extension;
            $contents = $upload->contents;
            $size = $upload->size;
        } else {
            $ext = strtolower(pathinfo((string) $cmd->file->getClientFilename(), PATHINFO_EXTENSION));
            $stream = $cmd->file->getStream();
            $stream->rewind();
            $contents = $stream->getContents();
            $size = $cmd->file->getSize();
        }

        $private = $this->privateStorage !== null;
        $name = $private
            ? 'transcriptions/' . Uuid::uuid4()->toString() . '.' . $ext
            : $this->cdn->generatePath($ext, $ws, $user);
        ($private ? $this->privateStorage : $this->cdn)->write($name, $contents);

        $correlation = Uuid::uuid7()->toString();
        $transcriptionReservation = null;
        $titleReservation = null;

        try {
            $transcriptionReservation = $this->reserve(
                $ws,
                $cmd->model,
                'transcription',
                $correlation
            );
            $service = $this->factory->create(
                TranscriptionServiceInterface::class,
                $cmd->model
            );

            $resp = $service->generateTranscription(
                $cmd->model,
                $this->streamFactory->createStream($contents),
                array_merge(
                    $cmd->params,
                    [
                        'filename' => $upload?->filename
                            ?? (string) $cmd->file->getClientFilename(),
                        'mime_type' => $upload
                            ? $this->providerAudioMimeType(
                                $upload->extension,
                                $upload->mimeType,
                            )
                            : (string) $cmd->file->getClientMediaType(),
                    ]
                )
            );

            $this->settle($transcriptionReservation, $ws, $resp->cost, $cmd->model);

            $titleModel = $ws->getSubscription()
                ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                : new Model('gpt-3.5-turbo');
            $titleReservation = $this->reserve($ws, $titleModel, 'title', $correlation);
            $service = $this->factory->create(
                TitleServiceInterface::class,
                $titleModel
            );

            $content = new Content($resp->transcription->text);
            $titleResp = $service->generateTitle(
                $content,
                $titleModel
            );
            $this->settle($titleReservation, $ws, $titleResp->cost, $titleModel);

            $file = new FileEntity(
                new Storage($private
                    ? PrivateStorageInterface::LOOKUP_KEY
                    : $this->cdn->getAdapterLookupKey()),
                new ObjectKey($name),
                $private ? new Url() : new Url($this->cdn->getUrl($name)),
                new Size($size)
            );

        /** @var CreditCount */
            $cost = $resp->cost;
            $cost = new CreditCount(
                (float) $cost->value + (float) $titleResp->cost->value
            );

            $entity = new TranscriptionEntity(
                $ws,
                $user,
                $file,
                $titleResp->title,
                $resp->transcription,
                $cmd->model,
                RequestParams::fromArray($cmd->params),
                $cost
            );

            $this->repo->add($entity);
            if ($this->reservations === null) {
                $this->billing->consume($ws, $resp->cost, $cmd->model);
                $this->billing->consume($ws, $titleResp->cost, $titleModel);
            }

            return $entity;
        } catch (Throwable $th) {
            $this->reservations?->release($transcriptionReservation, $ws);
            $this->reservations?->release($titleReservation, $ws);
            if (($private ? $this->privateStorage : $this->cdn)->fileExists($name)) {
                ($private ? $this->privateStorage : $this->cdn)->delete($name);
            }
            throw $th;
        }
    }

    private function reserve(
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $correlation,
    ): ?string {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        return $this->reservations->reserve(
            $workspace,
            $this->costCalculator->estimate($model),
            $model,
            $operation,
            $correlation
        );
    }

    private function settle(
        ?string $reservation,
        WorkspaceEntity $workspace,
        CreditCount $cost,
        Model $model,
    ): void {
        $this->reservations?->settle($reservation, $workspace, $cost, $model);
    }

    private function providerAudioMimeType(
        string $extension,
        string $detectedMimeType,
    ): string {
        return match ($extension) {
            'webm' => 'audio/webm',
            'm4a' => 'audio/mp4',
            'mp3', 'mpeg', 'mpga' => 'audio/mpeg',
            'flac' => 'audio/flac',
            default => $detectedMimeType,
        };
    }
}
