<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Custom;

use Ai\Domain\Rerank\RerankServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;

class RerankService extends AbstractBaseService implements RerankServiceInterface
{
    public function __construct(
        private Client $client,
        private CostCalculator $calc,
        private Helper $helper,
        ModelRegistry $registry,
    ) {
        parent::__construct(
            $registry,
            filters: [
                'custom' => true,
                'model.custom' => true,
                'model.type' => 'rerank',
            ]
        );
    }

    /**
     * @param array<int,string> $documents
     */
    #[Override]
    public function rerank(
        Model $model,
        string $query,
        array $documents,
        int $topN = 5
    ): array {
        $documents = array_values(array_filter(
            array_map(
                static fn(mixed $document): string => trim((string) $document),
                $documents
            ),
            static fn(string $document): bool => $document !== ''
        ));

        if ($documents === []) {
            return [
                'results' => [],
                'cost' => new CreditCount(0),
                'model' => $model->value,
                'provider' => null,
                'usage' => [],
            ];
        }

        $query = trim($query);
        if ($query === '') {
            throw new RuntimeException('A rerank query is required.');
        }

        $modelConfig = $this->getModelConfig($model);
        $modelName = $this->helper->resolveModelName($model, $modelConfig);

        $response = $this->client->sendRequest($model, 'POST', '/rerank', [
            'documents' => $documents,
            'model' => $modelName,
            'query' => $query,
            'top_n' => max(1, min($topN, count($documents))),
        ]);

        $payload = json_decode((string) $response->getBody(), true);
        if (!is_array($payload)) {
            throw new RuntimeException('Unable to parse rerank response.');
        }

        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $searchUnits = (float) ($usage['search_units'] ?? 1);
        $cost = $this->calc->calculate(max(1, $searchUnits), $model);

        $results = [];
        foreach (($payload['results'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $index = (int) ($item['index'] ?? -1);
            if (!isset($documents[$index])) {
                continue;
            }

            $document = $item['document']['text'] ?? $documents[$index];
            $results[] = [
                'index' => $index,
                'score' => (float) ($item['relevance_score'] ?? 0),
                'text' => (string) $document,
            ];
        }

        return [
            'results' => $results,
            'cost' => $cost,
            'model' => isset($payload['model']) ? (string) $payload['model'] : $model->value,
            'provider' => isset($payload['provider']) ? (string) $payload['provider'] : null,
            'usage' => $usage,
        ];
    }
}
