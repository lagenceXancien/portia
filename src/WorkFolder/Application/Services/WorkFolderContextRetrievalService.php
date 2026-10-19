<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Embedding\VectorStoreInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderContextBlockRepositoryInterface;

class WorkFolderContextRetrievalService
{
    private const SEMANTIC_LIMIT = 32;
    private const FINAL_LIMIT = 32;

    public function __construct(
        private WorkFolderContextIndexService $index,
        private WorkFolderContextBlockRepositoryInterface $blocks,
        private WorkFolderContextPackBuilder $packer,
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    public function retrieve(
        WorkFolderEntity $folder,
        string $query,
        int $budgetTokens = 5000
    ): WorkFolderContextRetrievalResult {
        $indexResult = $this->index->ensureIndexed($folder);
        $folderBlocks = iterator_to_array(
            $this->blocks
                ->filterByFolder($folder)
                ->excludeExternalManagedSources()
        );
        $folderBlocks = array_values(array_filter(
            $folderBlocks,
            static fn(mixed $block): bool => $block instanceof WorkFolderContextBlockEntity
                && $block->getSourceType() !== 'sharepoint_import'
        ));

        $cost = $indexResult->cost;
        $semanticScores = [];
        $semanticAvailable = false;

        try {
            $semantic = $this->semanticScores($folder, $query, $folderBlocks);
            $semanticScores = $semantic['scores'];
            $cost = new CreditCount($cost->value + $semantic['cost']->value);
            $semanticAvailable = true;
        } catch (Throwable) {
            $semanticScores = [];
        }

        $ranked = $this->rank($folderBlocks, $query, $semanticScores, $semanticAvailable);
        $ranked = array_slice($ranked, 0, self::FINAL_LIMIT);
        $packed = $this->packer->pack($ranked, $budgetTokens);

        return new WorkFolderContextRetrievalResult(
            $packed['blocks'],
            count($folderBlocks),
            count($packed['blocks']),
            $packed['omitted'],
            $packed['budget_tokens'],
            $indexResult->status,
            $cost
        );
    }

    /**
     * @param array<int,WorkFolderContextBlockEntity> $blocks
     * @return array{scores: array<string,float>, cost: CreditCount}
     */
    private function semanticScores(WorkFolderEntity $folder, string $query, array $blocks): array
    {
        if ($blocks === [] || trim($query) === '') {
            return ['scores' => [], 'cost' => new CreditCount(0)];
        }

        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
        $response = $service->generateEmbedding($model, $query);
        $vector = $response->embedding->value[0]['embedding'] ?? [];

        if (!is_array($vector) || $vector === []) {
            return ['scores' => [], 'cost' => $response->cost];
        }

        $context = new WorkFolderContextBlockVectorContext(
            $folder,
            array_map(static fn(WorkFolderContextBlockEntity $block) => $block->getId(), $blocks)
        );

        $results = $this->store->search($vector, $context, self::SEMANTIC_LIMIT);
        $scores = [];

        foreach ($results as $result) {
            $id = $this->parseBlockId((string) ($result['content'] ?? ''));
            if ($id === null) {
                continue;
            }

            $scores[$id] = max($scores[$id] ?? 0.0, (float) ($result['similarity'] ?? 0.0));
        }

        return ['scores' => $scores, 'cost' => $response->cost];
    }

    /**
     * @param array<int,WorkFolderContextBlockEntity> $blocks
     * @param array<string,float> $semanticScores
     * @return array<int,WorkFolderContextRetrievedBlock>
     */
    private function rank(
        array $blocks,
        string $query,
        array $semanticScores,
        bool $semanticAvailable
    ): array {
        $terms = $this->terms($query);
        $intent = $this->intent($query);
        $ranked = [];

        foreach ($blocks as $block) {
            $id = (string) $block->getId();
            $semantic = $semanticScores[$id] ?? null;
            $lexical = $this->lexicalScore($block, $terms);
            $typeBoost = $this->typeBoost($block->getSourceType(), $intent);
            $recentBoost = $this->recentBoost($block);
            $exactBoost = $this->exactMatchBoost($block, $query);

            $score = ($semanticAvailable ? (($semantic ?? 0.0) * 0.48) : 0.0)
                + ($lexical * 0.28)
                + ($block->getImportance() * 0.12)
                + $typeBoost
                + $recentBoost
                + $exactBoost;

            if (!$semanticAvailable && $lexical <= 0 && $typeBoost <= 0.02) {
                $score += $block->getImportance() * 0.25;
            }

            $ranked[] = new WorkFolderContextRetrievedBlock(
                $block,
                $score,
                $semantic,
                $lexical,
                array_values(array_filter([
                    $semantic !== null ? 'semantic' : null,
                    $lexical > 0 ? 'keyword' : null,
                    $typeBoost > 0 ? 'intent:' . $intent : null,
                    $recentBoost > 0 ? 'recent' : null,
                    $exactBoost > 0 ? 'exact' : null,
                ]))
            );
        }

        usort(
            $ranked,
            static fn(WorkFolderContextRetrievedBlock $a, WorkFolderContextRetrievedBlock $b): int =>
                $b->score <=> $a->score
        );

        return $ranked;
    }

    private function parseBlockId(string $content): ?string
    {
        if (preg_match('/\[\[work_folder_context_block_id:([^\]]+)\]\]/', $content, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @return array<int,string>
     */
    private function terms(string $query): array
    {
        $query = $this->normalize($query);
        preg_match_all('/[\p{L}\p{N}]{3,}/u', $query, $matches);

        return array_values(array_unique($matches[0] ?? []));
    }

    private function lexicalScore(WorkFolderContextBlockEntity $block, array $terms): float
    {
        if ($terms === []) {
            return 0.0;
        }

        $haystack = $this->normalize($block->getTitle() . ' ' . $block->getContent());
        $hits = 0;

        foreach ($terms as $term) {
            if (str_contains($haystack, $term)) {
                $hits++;
            }
        }

        return min(1.0, $hits / max(1, count($terms)));
    }

    private function exactMatchBoost(WorkFolderContextBlockEntity $block, string $query): float
    {
        $query = trim($this->normalize($query));
        if ($query === '' || mb_strlen($query) < 4) {
            return 0.0;
        }

        $title = $this->normalize($block->getTitle());
        $content = $this->normalize($block->getContent());

        if (str_contains($title, $query)) {
            return 0.12;
        }

        return str_contains($content, $query) ? 0.06 : 0.0;
    }

    private function intent(string $query): string
    {
        $q = $this->normalize($query);

        if (preg_match('/contact|email|mail|telephone|téléphone|client principal|interlocuteur/u', $q)) {
            return 'contact';
        }

        if (preg_match('/tache|tâche|deadline|echeance|échéance|statut|avance|avancement|priorite|priorité/u', $q)) {
            return 'task';
        }

        if (preg_match('/document|source|passage|retrouve|trouve|citation|fichier/u', $q)) {
            return 'document';
        }

        if (preg_match('/client|entreprise|besoin|secteur|site web|contexte/u', $q)) {
            return 'client';
        }

        if (preg_match('/resume|résume|synthese|synthèse|overview|global/u', $q)) {
            return 'summary';
        }

        return 'general';
    }

    private function typeBoost(string $type, string $intent): float
    {
        $map = [
            'contact' => ['client_contact' => 0.16],
            'task' => ['project_task' => 0.16, 'task_editor_document' => 0.08],
            'document' => ['task_editor_document' => 0.14, 'linked_library_item' => 0.12, 'linked_conversation' => 0.10],
            'client' => ['folder_profile' => 0.08, 'parent_folder_profile' => 0.12, 'client_contact' => 0.08],
            'summary' => ['folder_profile' => 0.12, 'parent_folder_profile' => 0.08, 'project_task' => 0.06],
        ];

        return $map[$intent][$type] ?? 0.0;
    }

    private function recentBoost(WorkFolderContextBlockEntity $block): float
    {
        $date = $block->getSourceUpdatedAt();
        if (!$date) {
            return 0.0;
        }

        $age = time() - $date->getTimestamp();
        if ($age < 0) {
            return 0.03;
        }

        return match (true) {
            $age <= 86400 * 7 => 0.05,
            $age <= 86400 * 30 => 0.03,
            $age <= 86400 * 90 => 0.01,
            default => 0.0,
        };
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return $ascii !== false ? $ascii : $value;
    }
}
