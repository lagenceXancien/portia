<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use User\Domain\Entities\UserEntity;

final class MemorySemanticSearchService
{
    private const SEARCH_LIMIT = 32;

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{scores:array<string,float>,cost:CreditCount}
     */
    public function scores(
        UserEntity $user,
        string $query,
        array $memories,
    ): array {
        return $this->scoresFromResponse(
            $user,
            $this->generate($query),
            $memories,
        );
    }

    public function generate(string $query): EmbeddingResponse
    {
        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(
            EmbeddingServiceInterface::class,
            $model,
        );

        return $service->generateEmbedding($model, $query);
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{scores:array<string,float>,cost:CreditCount}
     */
    public function scoresFromResponse(
        UserEntity $user,
        EmbeddingResponse $response,
        array $memories,
    ): array {
        $vector = $response->embedding->value[0]['embedding'] ?? [];
        if (!is_array($vector) || $vector === []) {
            return ['scores' => [], 'cost' => $response->cost];
        }

        $context = new MemoryVectorContext(
            $user,
            array_map(
                static fn(MemoryEntity $memory) => $memory->getId(),
                $memories,
            ),
        );
        $scores = [];
        $results = $this->store->search(
            $vector,
            $context,
            self::SEARCH_LIMIT,
        );
        foreach ($results as $result) {
            $memoryId = $this->parseMemoryId($result['content']);
            if ($memoryId === null) {
                continue;
            }

            $scores[$memoryId] = max(
                $scores[$memoryId] ?? 0.0,
                $result['similarity'],
            );
        }

        return ['scores' => $scores, 'cost' => $response->cost];
    }

    private function parseMemoryId(string $content): ?string
    {
        $matched = preg_match(
            '/\[\[memory_id:([^\]]+)\]\]/',
            $content,
            $matches,
        );

        return $matched === 1 ? trim($matches[1]) : null;
    }
}
