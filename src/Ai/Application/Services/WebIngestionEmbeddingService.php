<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Easy\Container\Attributes\Inject;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WebIngestionEmbeddingService
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WebIngestionEmbeddingResultService $results,
        private WebIngestionBillingService $billing,
        private WebIngestionOperationService $operations,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    public function embed(
        WorkspaceEntity $workspace,
        AbstractDataUnitEntity $source,
        string $content,
        string $correlationSeed,
        string $canonicalUrl,
    ): CreditCount {
        if ($content === '') {
            return new CreditCount(0);
        }

        $model = new Model($this->embeddingModel);
        $contentHash = hash('sha256', $content);
        $reservation = $this->billing->reserve(
            $workspace,
            $this->billing->estimateEmbeddingCost($content, $model),
            $model,
            'web_import_embedding',
            $this->operations->operationCorrelation(
                $correlationSeed,
                $canonicalUrl . ':' . $contentHash,
            ),
            requestFingerprint: $this->operations->fingerprint([
                'operation' => 'embedding',
                'model' => $model->value,
                'content_hash' => $contentHash,
            ]),
        );

        $stored = $this->operations->result(
            $reservation,
            $workspace,
        );
        if ($stored !== null) {
            $response = $this->results->decode($stored, $content);
            try {
                $this->results->persist($source, $response);
            } finally {
                if (!$this->billing->isCompletedReplay($reservation)) {
                    $this->billing->settle(
                        $reservation,
                        $workspace,
                        $response->cost,
                        $model,
                    );
                }
            }
            $this->operations->clear(
                $reservation,
                $workspace,
            );

            return new CreditCount(0);
        }
        if ($this->billing->isCompletedReplay($reservation)) {
            return new CreditCount(0);
        }
        $this->billing->claimProviderCall($reservation, $workspace);

        $embedding = $this->generate(
            $workspace,
            $reservation,
            $model,
            $content,
        );

        try {
            $this->operations->store(
                $reservation,
                $workspace,
                $this->results->encode($embedding),
            );
        } catch (Throwable $error) {
            $this->billing->settle(
                $reservation,
                $workspace,
                $embedding->cost,
                $model,
            );
            throw $error;
        }
        try {
            $this->results->persist($source, $embedding);
        } finally {
            $this->billing->settle(
                $reservation,
                $workspace,
                $embedding->cost,
                $model,
            );
        }
        $this->operations->clear(
            $reservation,
            $workspace,
        );

        return $embedding->cost;
    }

    private function generate(
        WorkspaceEntity $workspace,
        ?CreditReservationHandle $reservation,
        Model $model,
        string $content,
    ): EmbeddingResponse {
        try {
            $service = $this->factory->create(
                EmbeddingServiceInterface::class,
                $model,
            );

            return $service->generateEmbedding($model, $content);
        } catch (Throwable $error) {
            $this->billing->release($reservation, $workspace);
            throw $error;
        }
    }
}
