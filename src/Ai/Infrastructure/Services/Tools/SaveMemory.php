<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\Memory\MemoryQuotaService;
use Ai\Application\Services\Memory\MemorySaveResult;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\MemoryKind;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class SaveMemory extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'save_memory';

    public function __construct(
        private MemoryWriteService $memories,
        private MemoryQuotaService $quota,

        #[Inject('option.features.tools.memory.is_enabled')]
        private ?bool $isEnabled = null,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'AUTOMATICALLY saves important LONG-TERM personal information about the user to memory. Call this tool when the user shares lasting facts about their identity, preferences, interests, job, location, or ongoing projects - information that will remain relevant across multiple conversations. DO NOT save temporary information, short-term plans, or task-specific context that is only relevant to the current conversation. Save each distinct fact separately.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'MEMORY SYSTEM: When the user shares personal information '
            . '(their name, job, preferences, location, interests, projects, '
            . 'or any facts about themselves), you MUST AUTOMATICALLY call the '
            . self::LOOKUP_KEY
            . ' tool to save it for future reference - even if they don\'t '
            . 'explicitly ask you to remember it. Make separate tool calls for '
            . 'each distinct piece of information. If the new fact CHANGES '
            . 'something you already know about them (they moved, changed job, '
            . 'or replaced an old preference), pass the id of the outdated '
            . 'memory in "replaces" instead of saving a second, contradictory '
            . 'memory.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "content" => [
                    "type" => "string",
                    "description" => "The information to save to memory."
                ],
                "kind" => [
                    "type" => "string",
                    "enum" => MemoryKind::values(),
                    "description" => "Category of memory: 'preference' (how the user wants you to respond, tone/format corrections), 'fact' (lasting identity, job, context), 'project_state' (ongoing initiative or milestone), or 'reference' (pointer to an external tool, contact, or resource). Defaults to 'fact'."
                ],
                "valid_until_days" => [
                    "type" => "integer",
                    "minimum" => 1,
                    "maximum" => 365,
                    "description" => "Optional number of days this memory remains relevant (useful for 'project_state' milestones). Omit for durable facts and preferences."
                ],
                "replaces" => [
                    "type" => "array",
                    "items" => ["type" => "string"],
                    "description" => "Ids of existing memories this new fact "
                        . "supersedes. Use it when the user changes something "
                        . "you already know - they moved city, changed job, or "
                        . "replaced an old preference. Only pass ids you have "
                        . "actually seen."
                ]
            ],
            "required" => ["content"]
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
        // L'exploitant peut couper l'enregistrement automatique sans couper la
        // memoire : l'utilisateur garde ses souvenirs et son ecran de gestion,
        // mais l'assistant n'en cree plus de lui-meme.
        if (!$this->quota->isAutoSaveEnabled($workspace)) {
            return new CallResponse(
                (string) json_encode([
                    'status' => 'disabled',
                    'message' => 'Automatic memory saving is turned off on '
                        . 'this plan. Tell the user they can add memories '
                        . 'themselves from their account.',
                ], JSON_PRETTY_PRINT),
                new CreditCount(0)
            );
        }

        $kind = isset($params['kind'])
            ? MemoryKind::fromInput($params['kind'])
            : null;
        $validUntil = $this->validUntil($params['valid_until_days'] ?? null);

        $result = $this->memories->save(
            $user,
            $workspace,
            (string) ($params['content'] ?? ''),
            $this->replaces($params['replaces'] ?? null),
            $kind,
            $validUntil,
        );

        return new CallResponse(
            json_encode([
                'status' => $result->status,
                'usage' => $result->usage,
                'memory_id' => $result->memory
                    ? (string) $result->memory->getId()->getValue()
                    : null,
                'kind' => $result->memory?->getKind()->value,
                'valid_until' => $result->memory?->getValidUntil()?->getTimestamp(),
                'replaced' => $result->replaced,
                // Les voisins proches sans etre identiques : de quoi decider
                // d'un `replaces` de suivi si l'un d'eux est desormais faux.
                'similar' => $result->similar,
                'message' => self::MESSAGES[$result->status] ?? 'Memory processed.',
            ], JSON_PRETTY_PRINT),
            $result->cost
        );
    }

    private function validUntil(mixed $days): ?DateTimeImmutable
    {
        if (!is_int($days) && !(is_string($days) && preg_match('/^\d+$/', $days) === 1)) {
            return null;
        }

        $bounded = max(1, min(365, (int) $days));

        return (new DateTimeImmutable())->modify('+' . $bounded . ' days');
    }

    private const MESSAGES = [
        MemorySaveResult::CREATED => 'Information saved to memory.',
        MemorySaveResult::UPDATED => 'An existing memory said the same thing and was updated in place.',
        MemorySaveResult::DUPLICATE => 'This was already in memory; nothing was saved.',
        MemorySaveResult::REJECTED => 'Nothing to save.',
        MemorySaveResult::QUOTA_REACHED => 'The user\'s memory is full. Tell '
            . 'them to delete a memory, or ask you to forget one, before '
            . 'saving more.',
    ];

    /**
     * @return list<string>
     */
    private function replaces(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $ids[] = trim($item);
            }
        }

        return array_values(array_unique($ids));
    }
}
