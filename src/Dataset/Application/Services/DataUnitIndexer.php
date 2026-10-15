<?php

declare(strict_types=1);

namespace Dataset\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * L'index sémantique d'une source, écrit une fois pour toutes les entrées :
 * la création, le service de dossier, et la reprise demandée depuis l'écran.
 */
class DataUnitIndexer
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * À l'entrée d'un document : l'index est un confort de recherche, pas une
     * condition d'entrée. Un fournisseur absent ou en panne laisse la source
     * en place, sans vecteur, et le dit — `isIndexed()` reste faux.
     */
    public function bestEffort(
        AbstractDataUnitEntity $unit,
        ?string $embedable
    ): CreditCount {
        try {
            return $this->index($unit, $embedable);
        } catch (Throwable $error) {
            $this->logger?->warning(
                'Source stored without a semantic index',
                [
                    'exception' => $error,
                    'unit' => (string) $unit->getId(),
                    'model' => $this->embeddingModel,
                ]
            );

            return new CreditCount(0);
        }
    }

    /**
     * Le geste explicite, dont l'échec doit se voir.
     *
     * Une source sans texte extractible n'a rien à indexer : l'étape aboutit,
     * et la marquer évite de proposer indéfiniment une reprise sans objet.
     */
    public function index(
        AbstractDataUnitEntity $unit,
        ?string $embedable
    ): CreditCount {
        if ($embedable === null || trim($embedable) === '') {
            $unit->markIndexed();

            return new CreditCount(0);
        }

        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(
            EmbeddingServiceInterface::class,
            $model
        );
        $resp = $service->generateEmbedding($model, $embedable);

        $this->store->upsert($unit->getId(), $resp->embedding);
        $unit->markIndexed();

        return $resp->cost;
    }
}
