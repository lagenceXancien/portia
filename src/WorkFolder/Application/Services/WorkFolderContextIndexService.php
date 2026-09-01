<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderContextBlockRepositoryInterface;

class WorkFolderContextIndexService
{
    public function __construct(
        private WorkFolderContextBlockExtractor $extractor,
        private WorkFolderContextBlockRepositoryInterface $blocks,
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    public function ensureIndexed(WorkFolderEntity $folder): WorkFolderContextIndexResult
    {
        $data = $this->extractor->extract($folder);
        $hashes = $this->blocks->hashMapForFolder($folder);
        $sourceKeys = [];
        $changed = 0;
        $removed = 0;
        $errors = 0;
        $cost = new CreditCount(0);

        foreach ($data as $blockData) {
            $sourceKeys[] = $blockData->sourceKey;

            if (($hashes[$blockData->sourceKey] ?? null) === $blockData->hash()) {
                continue;
            }

            $block = $this->blocks->ofSourceKey($blockData->sourceKey)
                ?? new WorkFolderContextBlockEntity(
                    $folder->getWorkspace(),
                    $folder,
                    $blockData->sourceType,
                    $blockData->sourceId,
                    $blockData->sourceKey,
                    $blockData->title,
                    $blockData->content,
                    $blockData->metadata,
                    $blockData->hash(),
                    $blockData->importance,
                    $blockData->sourceUpdatedAt
                );

            $block->update(
                $blockData->sourceType,
                $blockData->sourceId,
                $blockData->sourceKey,
                $blockData->title,
                $blockData->content,
                $blockData->metadata,
                $blockData->hash(),
                $blockData->importance,
                $blockData->sourceUpdatedAt
            );

            $this->blocks->add($block);

            try {
                $embedding = $this->embeddingFor($blockData, (string) $block->getId());
                $this->store->upsert($block->getId(), $embedding['embedding']);
                $cost = new CreditCount($cost->value + $embedding['cost']->value);
            } catch (Throwable) {
                $errors++;
            }

            $changed++;
        }

        foreach ($this->blocks->obsoleteForFolder($folder, $sourceKeys) as $block) {
            try {
                $this->store->remove($block->getId());
            } catch (Throwable) {
                $errors++;
            }

            $this->blocks->remove($block);
            $removed++;
        }

        $this->blocks->flush();

        $status = $errors > 0
            ? 'partial'
            : ($hashes === [] ? 'created' : (($changed + $removed) > 0 ? 'updated' : 'fresh'));

        return new WorkFolderContextIndexResult(
            $status,
            count($data),
            $changed,
            $removed,
            $cost,
            $errors
        );
    }

    /**
     * @return array{embedding: Embedding, cost: CreditCount}
     */
    private function embeddingFor(WorkFolderContextBlockData $data, string $blockId): array
    {
        $model = new Model($this->embeddingModel);
        $service = $this->factory->create(EmbeddingServiceInterface::class, $model);
        $response = $service->generateEmbedding($model, $data->vectorText($blockId));

        $maps = [];
        foreach ($response->embedding->value ?? [] as $map) {
            $content = (string) ($map['content'] ?? '');
            $embedding = $map['embedding'] ?? [];

            if (!is_array($embedding)) {
                continue;
            }

            $maps[] = new EmbeddingMap(
                sprintf("[[work_folder_context_block_id:%s]]\n%s", $blockId, $content),
                $embedding
            );
        }

        return [
            'embedding' => new Embedding(...$maps),
            'cost' => $response->cost,
        ];
    }
}
