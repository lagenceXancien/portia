<?php

declare(strict_types=1);

namespace Dataset\Application\CommandHandlers;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\Commands\IndexDataUnitCommand;
use Dataset\Application\Services\DataUnitIndexer;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Container\Attributes\Inject;
use File\Infrastructure\FileService;
use Ramsey\Uuid\Uuid;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reprendre l'indexation d'une source déjà stockée, sans la téléverser à
 * nouveau. Le geste est explicite et coûte des crédits : son échec remonte,
 * au contraire de celui qui accompagne l'entrée d'un document.
 */
class IndexDataUnitCommandHandler
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
        private FileService $files,
        private DocumentReader $reader,
        private BillingService $billing,
        private DataUnitIndexer $indexer,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        #[Inject('option.billing.charge_for_data_units')]
        private bool $chargeForDataUnits = true,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
    ) {
    }

    public function handle(IndexDataUnitCommand $cmd): AbstractDataUnitEntity
    {
        $unit = $cmd->id instanceof AbstractDataUnitEntity
            ? $cmd->id
            : $this->repo->ofId($cmd->id);

        // Déjà indexée : rien à refaire, et rien à facturer.
        if ($unit->isIndexed()) {
            return $unit;
        }

        $model = new Model($this->embeddingModel);
        $workspace = $unit->getWorkspace();
        $reservation = null;

        if ($workspace && $this->chargeForDataUnits) {
            $this->billing->assertCanConsume($workspace, $model);
            if ($this->reservations !== null && $this->costCalculator !== null) {
                $reservation = $this->reservations->reserve(
                    $workspace,
                    $this->costCalculator->estimate($model),
                    $model,
                    'source_embedding',
                    Uuid::uuid7()->toString()
                );
            }
        }

        try {
            $cost = $this->indexer->index($unit, $this->text($unit));
            // Ce que la source a coûté en tout, cette reprise comprise.
            $unit->setCost(new CreditCount(
                (float) $unit->getCost()->value + (float) $cost->value
            ));
            $this->settleCost($reservation, $cost, $workspace, $model);

            return $unit;
        } catch (Throwable $error) {
            if ($workspace) {
                $this->reservations?->release($reservation, $workspace);
            }

            throw $error;
        }
    }

    /** Le texte à indexer, relu depuis ce qui est déjà stocké. */
    private function text(AbstractDataUnitEntity $unit): ?string
    {
        if ($unit instanceof FileUnitEntity) {
            $file = $unit->getFile();

            return $this->reader->read(
                $this->files->getFileContents($file),
                pathinfo($file->getObjectKey()->value, PATHINFO_EXTENSION)
            );
        }

        if ($unit instanceof LinkUnitEntity) {
            return $this->reader->readFromUrl($unit->getUrl()->value);
        }

        return null;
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
            $this->reservations->settle($reservation, $workspace, $cost, $model);
            return;
        }

        $this->billing->consume($workspace, $cost, $model);
    }
}
