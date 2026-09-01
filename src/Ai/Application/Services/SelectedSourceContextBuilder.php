<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Embedding\SingleDataUnitVectorContext;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Easy\Container\Attributes\Inject;

class SelectedSourceContextBuilder
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,

        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    /**
     * @return array{prompt:string,cost:CreditCount,snippets:array<int,string>}
     */
    public function build(
        string $prompt,
        array $params,
        AbstractDataUnitEntity $source,
        int $limit = 5,
    ): array {
        $query = $this->resolveSearchText($params, $prompt);
        if ($query === '') {
            return [
                'prompt' => $prompt,
                'cost' => new CreditCount(0),
                'snippets' => [],
            ];
        }

        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(
            EmbeddingServiceInterface::class,
            $model
        );

        $resp = $service->generateEmbedding($model, $query);
        $searchVector = $resp->embedding->value[0]['embedding'] ?? [];
        if (!is_array($searchVector) || $searchVector === []) {
            return [
                'prompt' => $prompt,
                'cost' => $resp->cost,
                'snippets' => [],
            ];
        }

        $results = $this->store->search(
            $searchVector,
            new SingleDataUnitVectorContext($source->getId()),
            $limit
        );

        $snippets = [];
        foreach ($results as $result) {
            $content = trim((string) ($result['content'] ?? ''));
            if ($content === '' || in_array($content, $snippets, true)) {
                continue;
            }

            $snippets[] = $content;
        }

        if ($snippets === []) {
            return [
                'prompt' => $prompt,
                'cost' => $resp->cost,
                'snippets' => [],
            ];
        }

        $context = implode(
            "\n\n",
            array_map(
                static fn(string $snippet, int $index): string => sprintf(
                    '[Extrait %d]%s%s',
                    $index + 1,
                    PHP_EOL,
                    $snippet
                ),
                $snippets,
                array_keys($snippets)
            )
        );

        return [
            'prompt' => trim(
                "Utilise les extraits de source ci-dessous quand ils sont pertinents et factuels. "
                . "Si une information n'est pas appuyée par ces extraits, ne l'invente pas."
                . PHP_EOL . PHP_EOL
                . "Extraits de source :" . PHP_EOL
                . $context
                . PHP_EOL . PHP_EOL
                . "Tâche :" . PHP_EOL
                . $prompt
            ),
            'cost' => $resp->cost,
            'snippets' => $snippets,
        ];
    }

    private function resolveSearchText(array $params, string $fallback): string
    {
        $ignored = ['temperature', 'source_id'];
        $parts = [];

        foreach ($params as $key => $value) {
            if (in_array((string) $key, $ignored, true)) {
                continue;
            }

            if (is_string($value) || is_numeric($value)) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $parts[] = $value;
                }
            }
        }

        $query = trim(implode("\n", $parts));
        return $query !== '' ? $query : trim($fallback);
    }
}
