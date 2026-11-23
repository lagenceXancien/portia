<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\ProcessSheet;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\{CallResponse, ToolInterface};
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The chat writes the sheet of a process the owner wants (lot 1, 15/11), as it writes an Agent's: it never makes
 * it, the right pane shows the sheet and the owner makes it, with the Agents and the method it needs, in one click.
 */
final class ProcessSheetTool implements ToolInterface
{
    public const KEY = 'process_sheet';

    public function __construct(private ProcessSheet $sheets)
    {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Writes the sheet of a process (a workflow: what starts it, its steps in order, who does each, the waits '
            . 'and approvals) the person wants to set up or change, with the Agents its steps need and the method they follow. '
            . 'Call it first without a sheet: it returns how to write it. Then call it with the whole sheet each time it '
            . 'changes; the person reads it beside the chat and makes it. Nothing is created by this tool.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sheet' => [
                    'type' => 'object',
                    'description' => 'The whole sheet, as the guide returned by a first call says. Leave it out to read the guide.',
                    'properties' => [
                        'text' => ['type' => 'string'],
                        'process_id' => ['type' => 'string', 'description' => 'Only to change a process that exists: its id, as quoted.'],
                        'new_agents' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'name' => ['type' => 'string'], 'role' => ['type' => 'string'], 'instructions' => ['type' => 'string'],
                        ]]],
                        'savoir_faire' => ['type' => 'object', 'properties' => [
                            'name' => ['type' => 'string'], 'when' => ['type' => 'string'], 'steps' => ['type' => 'string'],
                        ]],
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
        $agents = $this->sheets->workingAlone($workspace, $user);
        $sheet = $params['sheet'] ?? null;
        if (!is_array($sheet) || $sheet === []) {
            return new CallResponse(ProcessSheet::guide($agents), new CreditCount(0));
        }
        $read = ProcessSheet::sheet($sheet, $agents);
        // What the reader could not take: the model fixes it before the person sees a sheet that would not make.
        $status = $read['name'] === '' || $read['steps'] === [] ? 'incomplete' : 'prepared';

        return new CallResponse((string) json_encode(['status' => $status, 'sheet' => $read],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), new CreditCount(0));
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }
}
