<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\AbstractDataUnitEntity;

/**
 * Encodes transient embedding results and owns vector-store persistence.
 */
final class WebIngestionEmbeddingResultService
{
    public function __construct(
        private VectorStoreInterface $store,
    ) {
    }

    public function persist(
        AbstractDataUnitEntity $source,
        EmbeddingResponse $response,
    ): void {
        $this->store->upsert(
            $source->getId(),
            $response->embedding,
        );
        $source->setCost($response->cost);
    }

    /**
     * @return array{embedding:array<mixed>,cost:float}
     */
    public function encode(EmbeddingResponse $response): array
    {
        return [
            'embedding' => array_map(
                static fn(array $map): array => [
                    'embedding' => $map['embedding'],
                ],
                $response->embedding->value ?? [],
            ),
            'cost' => (float) ($response->cost->value ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function decode(
        array $payload,
        string $fallbackContent,
    ): EmbeddingResponse {
        $maps = [];
        $storedMaps = $payload['embedding'] ?? [];
        foreach (is_array($storedMaps) ? $storedMaps : [] as $storedMap) {
            if (!is_array($storedMap)) {
                continue;
            }
            $vector = $storedMap['embedding'] ?? null;
            if (!is_array($vector)) {
                continue;
            }
            $maps[] = new EmbeddingMap($fallbackContent, $vector);
        }

        return new EmbeddingResponse(
            new Embedding(...$maps),
            new CreditCount((float) ($payload['cost'] ?? 0)),
        );
    }
}
