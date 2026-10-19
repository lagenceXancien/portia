<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Throwable;

/**
 * Provider generation and vector-store persistence for one memory.
 */
final class MemoryVectorIndexService
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    public function index(MemoryEntity $memory): CreditCount
    {
        $response = $this->generate($memory);
        $this->persist($memory, $response);

        return $response->cost;
    }

    /**
     * Performs only provider egress. The caller may durably record this
     * response before attempting vector-store persistence.
     */
    public function generate(MemoryEntity $memory): EmbeddingResponse
    {
        $content = (string) $memory->getContent()->value;
        if (trim($content) === '') {
            return new EmbeddingResponse(
                new Embedding(),
                new CreditCount(0),
            );
        }

        $memoryId = (string) $memory->getId()->getValue();
        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(
            EmbeddingServiceInterface::class,
            $model,
        );
        $response = $service->generateEmbedding($model, $content);

        return new EmbeddingResponse(
            $this->prefixedEmbedding($response, $memoryId),
            $response->cost,
        );
    }

    public function persist(
        MemoryEntity $memory,
        EmbeddingResponse $response,
    ): void {
        if (trim((string) $memory->getContent()->value) !== '') {
            $this->store->upsert(
                $memory->getId(),
                $response->embedding,
            );
        }
        $memory->markIndexed();
    }

    public function drop(MemoryEntity $memory): void
    {
        try {
            $this->store->remove($memory->getId());
        } catch (Throwable) {
            // An already absent vector requires no recovery.
        }
    }

    private function prefixedEmbedding(
        EmbeddingResponse $response,
        string $memoryId,
    ): Embedding {
        $maps = [];
        foreach ($response->embedding->value ?? [] as $map) {
            if ($map['embedding'] === []) {
                continue;
            }

            $maps[] = new EmbeddingMap(
                sprintf(
                    "[[memory_id:%s]]\n%s",
                    $memoryId,
                    $map['content'],
                ),
                $map['embedding'],
            );
        }

        return new Embedding(...$maps);
    }
}
