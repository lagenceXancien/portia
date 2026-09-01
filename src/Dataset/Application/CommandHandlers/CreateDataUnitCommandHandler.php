<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\Commands\CreateDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Title;
use Dataset\Domain\ValueObjects\Url as DatasetUrl;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

class CreateDataUnitCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
        private PrivateStorageInterface $privateStorage,
        private UploadPolicy $uploadPolicy,
        private DocumentReader $reader,
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        private BillingService $billing,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        #[Inject('option.billing.charge_for_data_units')]
        private bool $chargeForDataUnits = true,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
    ) {
    }

    public function handle(CreateDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        set_time_limit(0);

        $model = new Model($this->embeddingModel);
        $reservation = null;
        $resource = null;

        if ($cmd->workspace && $this->chargeForDataUnits) {
            $this->billing->assertCanConsume($cmd->workspace, $model);
            if ($this->reservations !== null && $this->costCalculator !== null) {
                $reservation = $this->reservations->reserve(
                    $cmd->workspace,
                    $this->costCalculator->estimate($model),
                    $model,
                    'source_embedding',
                    Uuid::uuid7()->toString()
                );
            }
        }

        try {
            if ($cmd->file) {
                $resource = $this->getFileResourceEntity($cmd->file);
            } elseif ($cmd->url) {
                $resource = $this->getPageResourceEntity($cmd->url);
            }

            if (!$resource) {
                throw new RuntimeException('Invalid command');
            }

            if ($cmd->visibility && $cmd->visibility !== Visibility::PUBLIC) {
                // Public visibility for data units is not allowed
                $resource->setVisibility($cmd->visibility);
            }

            if ($cmd->workspace && $cmd->user) {
                $resource->setOwner($cmd->workspace, $cmd->user);
            }

            $this->repo->add($resource);
            $this->settleCost(
                $reservation,
                $resource->getCost(),
                $cmd->workspace,
                $model
            );

            return $resource;
        } catch (Throwable $error) {
            if ($cmd->workspace) {
                $this->reservations?->release($reservation, $cmd->workspace);
            }

            throw $error;
        }
    }

    private function settleCost(
        ?string $reservation,
        CreditCount $cost,
        ?WorkspaceEntity $workspace,
        Model $model,
    ): void {
        if (!$workspace || !$this->chargeForDataUnits) {
            return;
        }

        if ($this->reservations !== null) {
            $this->reservations->settle(
                $reservation,
                $workspace,
                $cost,
                $model
            );
            return;
        }

        $this->billing->consume($workspace, $cost, $model);
    }

    private function getFileResourceEntity(
        UploadedFileInterface $file
    ): FileUnitEntity {
        $upload = $this->uploadPolicy->validate($file, UploadKind::SOURCE);
        $name = 'sources/' . Uuid::uuid4()->toString()
            . '.' . $upload->extension;
        $this->privateStorage->write($name, $upload->contents);

        $fe = new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($name),
            new Url(),
            new Size($upload->size)
        );

        $resource = new FileUnitEntity($fe);
        $resource->setTitle(
            new Title(
                $upload->filename ?
                    $this->getHumanReadableFileName($upload->filename)
                    : null
            )
        );

        try {
            $embedable = $this->reader->read(
                $upload->contents,
                $upload->extension
            );
            if ($embedable) {
                $model = new Model($this->embeddingModel);
                $service = $this->factory->create(
                    EmbeddingServiceInterface::class,
                    $model
                );
                $resp = $service->generateEmbedding($model, $embedable);

                $this->store->upsert($resource->getId(), $resp->embedding);
                $resource->setCost($resp->cost);
            }
        } catch (Throwable $error) {
            if ($this->privateStorage->fileExists($name)) {
                $this->privateStorage->delete($name);
            }

            throw $error;
        }

        return $resource;
    }

    private function getHumanReadableFileName(string $fileName): string
    {
        // Remove file extension
        $name = pathinfo($fileName, PATHINFO_FILENAME);

        // Replace underscores and hyphens with spaces
        $name = str_replace(['_', '-'], ' ', $name);

        // Remove multiple consecutive spaces
        $name = preg_replace('/\s+/', ' ', $name);

        // Trim leading and trailing spaces
        $name = trim($name);

        // Capitalize the first letter of each word
        return mb_convert_case(
            $name,
            MB_CASE_TITLE,
            "UTF-8"
        );
    }

    private function getPageResourceEntity(
        DatasetUrl $url
    ): LinkUnitEntity {
        $embedable = $this->reader->readFromUrl($url->value);
        $unit = new LinkUnitEntity($url);

        if ($embedable) {
            $model = new Model($this->embeddingModel);
            $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
            $resp = $service->generateEmbedding($model, $embedable);

            $embedding = $resp->embedding;
            $this->store->upsert($unit->getId(), $embedding);
            $cost = $resp->cost;

            $unit->setCost($cost);
        }

        return $unit;
    }
}
