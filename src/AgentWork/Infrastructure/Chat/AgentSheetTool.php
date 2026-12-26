<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\{AgentConnectors, AgentDefinitions, AgentSheet};
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\{CallResponse, ToolInterface};
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The chat writes the sheet of an Agent the owner of a shared workspace wants (14/11). It never makes it: the
 * card of its answer opens the sheet on the Agent's page, where the owner reads, changes and makes it.
 */
final class AgentSheetTool implements ToolInterface
{
    public const KEY = 'agent_sheet';

    public function __construct(private AgentDefinitions $agents, private ?AgentConnectors $connectors = null) {}

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Writes the sheet of an AI Agent the person wants to make in this workspace: its name, job, tools, '
            . 'connectors and limits. Call it first without a sheet: it returns what an Agent may use and how to write it. '
            . 'Then call it with the whole sheet each time it changes; the person sees it on a card and makes the Agent '
            . 'from there. Nothing is created by this tool.';
    }

    public function getDefinitions(): array
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type' => 'object',
            'properties' => [
                'sheet' => [
                    'type' => 'object',
                    'description' => 'The whole sheet, as the guide returned by a first call says. Leave it out to read the guide.',
                    'properties' => [
                        'name' => ['type' => 'string'], 'role' => ['type' => 'string'], 'usage' => ['type' => 'string'],
                        'instructions' => ['type' => 'string'], 'model' => ['type' => 'string'],
                        'tools' => $list, 'connectors' => $list, 'gestures' => $list, 'gestures_ask' => $list,
                        'portia_access' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                        'automation' => ['type' => 'boolean'],
                        'run_budget' => ['type' => 'number',
                            'description' => 'The most one run may spend, in credits, when the person gave it.'],
                    ],
                ],
            ],
        ];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $models = $this->agents->scratchModels($workspace);
        if ($models === []) {
            return self::answer(['status' => 'unavailable', 'reason' => 'No AI model of the plan can run an Agent yet: an administrator sets it up.']);
        }
        $connectors = $this->connectors?->offered($workspace, $user) ?? [];
        $sheet = $params['sheet'] ?? null;
        if (!is_array($sheet) || $sheet === []) {
            return new CallResponse(AgentSheet::guide($models, $connectors), new CreditCount(0));
        }

        // Recette 08/12: a second « Nouveau prospect » was made beside the first. A name already taken is the same Agent.
        $name = mb_strtolower(trim((string) ($sheet['name'] ?? '')));
        foreach ($name === '' ? [] : $this->agents->availableFor($workspace, $user) as $agent) {
            if (mb_strtolower(trim($agent['name'])) === $name) {
                return self::answer(['status' => 'exists', 'agent_id' => (string) $agent['id'], 'name' => (string) $agent['name'],
                    'next' => 'An Agent of this name already exists in this workspace: use it (in a process, name it as it is). '
                        . 'Make another only if the person asks for a second one, under another name.']);
            }
        }

        return self::answer(['status' => 'prepared', 'sheet' => AgentSheet::sheet($sheet, $models, $connectors),
            'next' => 'The person reads the whole sheet beside the chat. Answer in one or two sentences: '
                . 'what you chose for them, and what is left for them to decide. Never list its content again.']);
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }

    private static function answer(array $data): CallResponse
    {
        return new CallResponse((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), new CreditCount(0));
    }
}
