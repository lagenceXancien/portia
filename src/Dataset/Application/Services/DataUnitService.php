<?php

declare(strict_types=1);

namespace Dataset\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Interfaces\DatasetOwnerInterface;
use Dataset\Domain\ValueObjects\Title;
use Dataset\Domain\ValueObjects\Url as DatasetUrl;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToWriteFile;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Nonstandard\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

class DataUnitService
{
    public function __construct(
        private PrivateStorageInterface $privateStorage,
        private UploadPolicy $uploadPolicy,
        private DocumentReader $reader,
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        private DataUnitCleanupService $cleanup,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        #[Inject('option.billing.charge_for_data_units')]
        private bool $chargeForDataUnits = true,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
    }

    /**
     * @throws RuntimeException
     * @throws UnableToWriteFile
     * @throws FilesystemException
     */
    public function createFromFile(
        UploadedFileInterface $file,
        DatasetOwnerInterface $owner,
        ?WorkspaceEntity $workspace = null,
    ): FileUnitEntity {
        $upload = $this->uploadPolicy->validate($file, UploadKind::SOURCE);
        $name = 'sources/' . Uuid::uuid4()->toString()
            . '.' . $upload->extension;
        $this->privateStorage->write($name, $upload->contents);

        $entity = new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($name),
            new Url(),
            new Size($upload->size)
        );

        $unit = new FileUnitEntity($entity);
        $unit->setTitle(
            new Title(
                $upload->filename
                    ? $this->getHumanReadableFileName($upload->filename)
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

                $this->store->upsert($unit->getId(), $resp->embedding);
                $unit->setCost($resp->cost);
            }

            $owner->addDataUnit($unit);
            $this->deductCost($unit->getCost(), $workspace);
        } catch (Throwable $error) {
            if ($this->privateStorage->fileExists($name)) {
                $this->privateStorage->delete($name);
            }

            try {
                $this->store->remove($unit->getId());
            } catch (Throwable) {
                // The vector store may not have been written yet.
            }

            throw $error;
        }

        return $unit;
    }

    /**
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     */
    public function createFromUrl(
        DatasetUrl $url,
        DatasetOwnerInterface $owner,
        ?WorkspaceEntity $workspace = null,
    ): LinkUnitEntity {
        $embedable = $this->reader->readFromUrl($url->value);
        $unit = new LinkUnitEntity($url);

        if ($embedable) {
            $model = new Model($this->embeddingModel);
            $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
            $resp = $service->generateEmbedding($model, $embedable);

            $this->store->upsert($unit->getId(), $resp->embedding);
            $unit->setCost($resp->cost);
        }

        $owner->addDataUnit($unit);
        $this->deductCost($unit->getCost(), $workspace);

        return $unit;
    }

    public function remove(
        DatasetOwnerInterface $owner,
        Id|AbstractDataUnitEntity $unit,
    ): void {
        $removed = $owner->removeDataUnit($unit);

        if (!$removed && $unit instanceof AbstractDataUnitEntity) {
            $removed = $unit;
        }

        if ($removed) {
            $this->cleanup->remove($removed);
        }
    }

    private function deductCost(
        CreditCount $cost,
        ?WorkspaceEntity $workspace = null
    ): void {
        if (!$workspace || !$this->chargeForDataUnits) {
            return;
        }

        $this->debit($workspace, $cost);
        $this->dispatcher->dispatch(new CreditUsageEvent($workspace, $cost));
    }

    private function getHumanReadableFileName(string $fileName): string
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $name = str_replace(['_', '-'], ' ', $name);
        $name = preg_replace('/\s+/', ' ', $name);
        $name = trim($name);

        return mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
    }

    /** Every debit goes through the credit ledger, which locks the workspace row (C2-31). */
    private function debit(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        if ($this->ledger === null) {
            $workspace->deductCredit($cost, $this->negativeBalance);

            return;
        }

        $this->ledger->apply($workspace, function () use ($workspace, $cost): void {
            $workspace->deductCredit($cost, $this->negativeBalance);
        });
    }
}
