<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\Memory\MemoryRetrievalService;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class GetMemory extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'get_memory';

    /** Ce que le modele peut demander au maximum, pour ne pas saturer le prompt. */
    private const MAX_TOP_N = 16;
    private const DEFAULT_TOP_N = 8;

    public function __construct(
        private MemoryRetrievalService $memories,
        #[Inject('option.features.tools.memory.is_enabled')]
        private ?bool $isEnabled = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Retrieves saved memories about the current user, ranked by '
            . 'relevance to a query. Returns personal information, '
            . 'preferences, and facts they previously shared.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'Use the ' . self::LOOKUP_KEY . ' tool when you need personal '
            . 'information about the user to answer their question (e.g., '
            . 'their name, preferences, background, or facts they previously '
            . 'shared). Pass a "query" describing what you are looking for, '
            . 'so the most relevant memories come back instead of merely the '
            . 'most recent ones.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "query" => [
                    "type" => "string",
                    "description" => "What you are looking for about the "
                        . "user, in their own words when possible. Used to "
                        . "rank memories by relevance."
                ],
                "top_n" => [
                    "type" => "integer",
                    "description" => "How many memories to return. Minimum 1, "
                        . "maximum " . self::MAX_TOP_N . ". Defaults to "
                        . self::DEFAULT_TOP_N . "."
                ]
            ],
            "required" => []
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
        $result = $this->memories->retrieve(
            $user,
            $workspace,
            (string) ($params['query'] ?? ''),
            $this->boundedTopN($params['top_n'] ?? self::DEFAULT_TOP_N),
        );

        $memories = [];
        foreach ($result->memories as $memory) {
            $memories[] = [
                // L'identifiant est ce qui permet au modele de demander un
                // remplacement (save_memory.replaces) ou un oubli.
                'id' => (string) $memory->getId()->getValue(),
                'content' => $memory->getContent(),
                'kind' => $memory->getKind()->value,
                'is_pinned' => $memory->isPinned(),
                'valid_until' => $memory->getValidUntil()?->getTimestamp(),
                'created_at' => $memory->getCreatedAt()->getTimestamp(),
            ];
        }

        $data = [
            'user' => [
                'id' => (string) $user->getId()->getValue(),
                'first_name' => $user->getFirstName(),
                'last_name' => $user->getLastName(),
            ],
            'memories' => $memories,
            'retrieval' => [
                'strategy' => $result->strategy,
                'returned_count' => $result->returnedCount(),
                'total_count' => $result->totalCount,
            ],
        ];

        $content = "What you already know about this user is listed below. <memory>: "
            . json_encode($data, JSON_PRETTY_PRINT) . "</memory>";

        return new CallResponse($content, $result->cost);
    }

    public function staticIndexFor(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): ?string {
        return $this->memories->staticIndex($user, $workspace);
    }

    private function boundedTopN(mixed $value): int
    {
        if (
            !is_int($value)
            && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)
        ) {
            return self::DEFAULT_TOP_N;
        }

        return max(1, min(self::MAX_TOP_N, (int) $value));
    }
}
