<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Ramsey\Uuid\Uuid;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class KnowledgeBase extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'knowledge_base';

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private VectorStoreInterface $store,
        private BillingService $billing,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Searches the knowledge base for relevant information based on your query. Returns the most relevant results in JSON format. Always prioritize using this tool when answering questions that might be covered in the knowledge base.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "query" => [
                    "type" => "string",
                    "description" => "Query to search the knowledge base for."
                ],
            ],
            "required" => ["query"]
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $query = $params['query'] ?? '';

        if (!$assistant) {
            return new CallResponse(
                json_encode(['error' => 'No assistant context provided']),
                new CreditCount(0)
            );
        }

        $model = new Model($this->embeddingModel);
        $this->billing->assertCanConsume($workspace, $model);
        $reservation = $this->reserve($workspace, $model);

        try {
            $service = $this->factory->create(
                EmbeddingServiceInterface::class,
                $model
            );

            $resp = $service->generateEmbedding($model, $query);
            $this->settle($reservation, $workspace, $resp->cost, $model);
        } catch (Throwable $error) {
            $this->reservations?->release($reservation, $workspace);
            throw $error;
        }
        $searchVector = $resp->embedding->value[0]['embedding'];

        $results = $this->store->search($searchVector, $assistant);

        $texts = array_map(function ($r) {
            return $r['content'];
        }, $results);

        $content = json_encode($texts, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($content === false) {
            $content = 'Failed to encode results: ' . json_last_error_msg();
        }

        return new CallResponse(
            $content,
            new CreditCount(0)
        );
    }

    private function reserve(WorkspaceEntity $workspace, Model $model): ?string
    {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        return $this->reservations->reserve(
            $workspace,
            $this->costCalculator->estimate($model),
            $model,
            'tool_knowledge_base',
            Uuid::uuid7()->toString()
        );
    }

    private function settle(
        ?string $reservation,
        WorkspaceEntity $workspace,
        CreditCount $cost,
        Model $model,
    ): void {
        if ($this->reservations !== null) {
            $this->reservations->settle($reservation, $workspace, $cost, $model);
            return;
        }

        $this->billing->consume($workspace, $cost, $model);
    }
}
