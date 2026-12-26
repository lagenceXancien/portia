<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the Agents did for a person, action after action: what changed something or was refused, who allowed it, and
 * the way back when there is one. Each person reads their own: a work is private to who asked for it.
 */
final class AgentJournal
{
    private const SHOWN = 10;
    private const SEARCHED = 50;
    /** Another Agent's actions passed over in one request, at most: « Show more » goes on from there. */
    private const TURNS = 20;

    public function __construct(private MissionStore $store, private MissionTools $tools)
    {
    }

    /** @return array{data:list<array<string,mixed>>,next:?string} */
    public function of(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?string $agent = null,
        ?string $before = null,
    ): array {
        $rows = [];
        $works = [];
        $space = (string) $workspace->getId();
        for ($turn = 0; $turn < self::TURNS; ++$turn) {
            $actions = $this->store->actionsOf($space, (string) $user->getId(), $before, self::SEARCHED);
            foreach ($actions as $action) {
                if (count($rows) === self::SHOWN) {
                    return ['data' => $rows, 'next' => $before];
                }
                $before = $action['id'];
                $work = $works[$action['parent_id']] ??= $this->store->get((string) $action['parent_id'], $space);
                $made = $work['payload']['configuration'] ?? [];
                $isTheirs = $agent === null || ($made['agent_definition_id'] ?? null) === $agent;
                if ($isTheirs && self::counts($action)) {
                    $rows[] = self::row($action, $work, (string) $user->getId());
                }
            }
            if (count($actions) < self::SEARCHED) {
                return ['data' => $rows, 'next' => null];
            }
        }

        return ['data' => $rows, 'next' => $before];
    }

    /** Takes one change back, for the person whose work it was. */
    public function undo(string $work, string $action, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $action = $this->store->get($action, (string) $workspace->getId());
        $isTheirs = $action['kind'] === 'operation' && $action['parent_id'] === $work
            && $action['owner_id'] === (string) $user->getId();
        if (!$isTheirs) {
            throw new MissionException('operation_not_found', 404);
        }
        if (isset($action['payload']['undone_at'])) {
            return self::row($action, $this->store->get($work), $action['owner_id']);
        }
        if ($action['status'] !== 'done' || !isset($action['payload']['undo'])) {
            throw new MissionException('undo_unavailable', 409);
        }
        $this->tools->undo($action['payload']['undo'], $workspace, $user);
        $action['payload']['undone_at'] = time();

        return self::row($this->store->save($action), $this->store->get($work), $action['owner_id']);
    }

    /** What the person took back in this conversation: its Agent would build on it otherwise. */
    public function undone(array $mission): string
    {
        $conversation = $mission['payload']['conversation_id'] ?? null;
        $lines = [];
        $works = $conversation === null ? []
            : $this->store->ofConversation($conversation, $mission['workspace_id'], $mission['owner_id'], 10);
        foreach ($works as $work) {
            foreach ($this->store->all('operation', $work['workspace_id'], $work['id']) as $action) {
                if (isset($action['payload']['undone_at'])) {
                    $lines[] = '- ' . MissionTools::operationLabel($action, $work);
                }
            }
        }

        return $lines === [] ? ''
            : "La personne a annulé ce que tu avais fait ; ne le refais que si elle le demande :\n"
            . implode("\n", $lines);
    }

    /** A reading is not an action, nor a question; one still waiting is not one yet. */
    private static function counts(array $action): bool
    {
        $isOver = in_array($action['status'], ['done', 'failed', 'rejected', 'reconciliation'], true);

        return $isOver && ($action['payload']['read_only'] ?? false) !== true
            && ($action['payload']['name'] ?? '') !== MissionTools::ELICITATION;
    }

    /** « Déposer un livrable » eight times over says nothing (25/12): which one, unless the Agent said it itself. */
    private static function said(array $action, array $work): string
    {
        $label = MissionTools::operationLabel($action, $work);
        $asked = $action['payload']['arguments'] ?? [];
        $about = isset($asked['what']) ? null : $asked['filename'] ?? $asked['text'] ?? $asked['title'] ?? null;

        return is_string($about) && trim($about) !== ''
            ? $label . ' : ' . mb_strimwidth(trim($about), 0, 120, '…') : $label;
    }

    private static function row(array $action, array $work, string $reader): array
    {
        $payload = $action['payload'];
        $said = json_decode((string) ($payload['result']['output'] ?? ''), true);
        $hasFailed = $action['status'] === 'done' && is_array($said) && ($said['ok'] ?? true) === false;

        return [
            'id' => $action['id'],
            'work_id' => $work['id'],
            'conversation_id' => $work['payload']['conversation_id'] ?? null,
            'agent' => $work['payload']['configuration']['agent_label'] ?? 'Agent',
            'what' => self::said($action, $work),
            'at' => (int) ($payload['approved_at'] ?? $action['created_at']),
            'status' => match (true) {
                isset($payload['undone_at']) => 'undone',
                $hasFailed => 'failed',
                default => $action['status'],
            },
            // Allowed or refused by the person, by a colleague, or carried out under the mode they chose.
            'decided' => match ($payload['approved_by'] ?? null) {
                null => null,
                $reader => 'you',
                default => 'someone',
            },
            'can_undo' => $action['status'] === 'done' && isset($payload['undo']) && !isset($payload['undone_at']),
        ];
    }
}
