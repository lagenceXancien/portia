<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\IsolateVoiceCommand;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\IsolatedVoice\VoiceIsolatorServiceInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\Services\BillingService;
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
use Ramsey\Uuid\Uuid;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class IsolateVoiceCommandHandler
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
        private ?\Ai\Application\Services\ModelGate $models = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
    ) {
    }

    public function handle(IsolateVoiceCommand $cmd): IsolatedVoiceEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->billing->assertCanConsume($ws, $cmd->model);
        $this->models?->assertUsable($cmd->model);

        $upload = $this->uploadPolicy?->validate($cmd->file, UploadKind::AUDIO);
        if ($upload !== null) {
            $ext = $upload->extension;
            $inputContents = $upload->contents;
            $inputSize = $upload->size;
        } else {
            $ext = strtolower(pathinfo((string) $cmd->file->getClientFilename(), PATHINFO_EXTENSION));
            $stream = $cmd->file->getStream();
            $stream->rewind();
            $inputContents = $stream->getContents();
            $inputSize = $cmd->file->getSize();
        }

        $inputIsPrivate = $this->privateStorage !== null;
        $name = $inputIsPrivate
            ? 'voice-isolation/' . Uuid::uuid4()->toString() . '.' . $ext
            : $this->cdn->generatePath($ext, $ws, $user);
        ($inputIsPrivate ? $this->privateStorage : $this->cdn)->write(
            $name,
            $inputContents
        );

        $inputFile = new FileEntity(
            new Storage($inputIsPrivate
                ? PrivateStorageInterface::LOOKUP_KEY
                : $this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            $inputIsPrivate ? new Url() : new Url($this->cdn->getUrl($name)),
            new Size($inputSize)
        );

        $outputName = null;
        try {
        // Create service
            $service = $this->factory->create(
                VoiceIsolatorServiceInterface::class,
                $cmd->model
            );

        // Generate isolated voice
        // $stream->rewind();
            $resp = $service->generateIsolatedVoice(
                $cmd->model,
                $this->streamFactory->createStream($inputContents),
                $cmd->params
            );

        // $resp->audioContent->rewind();
            $content = '';
            while (!$resp->audioContent->eof()) {
                $content .= $resp->audioContent->read(1);
            }

        // Save output file to CDN
            $outputName = $this->cdn->generatePath('mp3', $ws, $user);
            $this->cdn->write($outputName, $content);

            $outputFile = new FileEntity(
                new Storage($this->cdn->getAdapterLookupKey()),
                new ObjectKey($outputName),
                new Url($this->cdn->getUrl($outputName)),
                new Size(strlen($content))
            );

        /** @var CreditCount */
            $cost = $resp->cost;

            $entity = new IsolatedVoiceEntity(
                $ws,
                $user,
                $cmd->model,
                $inputFile,
                $outputFile,
                new Title($cmd->file->getClientFilename()),
                RequestParams::fromArray($cmd->params),
                $cost
            );

            $this->privateMode->apply($entity);
            $this->repo->add($entity);
            $this->billing->consume($ws, $cost, $cmd->model);

            return $entity;
        } catch (Throwable $th) {
            $storage = $inputIsPrivate ? $this->privateStorage : $this->cdn;
            if ($storage !== null && $storage->fileExists($inputFile->getObjectKey()->value)) {
                $storage->delete($inputFile->getObjectKey()->value);
            }
            if ($outputName !== null && $this->cdn->fileExists($outputName)) {
                $this->cdn->delete($outputName);
            }
            throw $th;
        }
    }
}
