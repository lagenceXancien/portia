<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Who sees which Agent in a workspace (trou n°3, 22/10). The owner names the
 * positions, gives each member one, and opens each Agent to positions or
 * people. An Agent the owner has not set stays hidden from the members.
 * The owner and the platform administrators always see every Agent.
 */
final class AgentAudience
{
    private const KIND = 'agent_audience';
    private const KEY = 'settings';
    private const EMPTY = ['positions' => [], 'members' => [], 'agents' => []];

    public function __construct(private MissionStore $store) {}

    /** @return array{positions:list<array{id:string,name:string,description:string}>,members:array<string,string>,agents:array<string,array{positions:list<string>,users:list<string>}>} */
    public function settings(WorkspaceEntity $workspace): array
    {
        $row = $this->store->byKey(self::KIND, (string) $workspace->getId(), self::KEY);

        return array_replace(self::EMPTY, $row['payload'] ?? []);
    }

    public function allows(WorkspaceEntity $workspace, UserEntity $user, string $agentId): bool
    {
        if (self::seesAll($workspace, $user)) { return true; }
        $settings = $this->settings($workspace);
        $audience = $settings['agents'][$agentId] ?? null;
        if ($audience === null) { return false; }
        $id = (string) $user->getId();
        $position = $settings['members'][$id] ?? null;

        return in_array($id, $audience['users'], true)
            || ($position !== null && in_array($position, $audience['positions'], true));
    }

    /** @return null|array{name:string,description:string} */
    public function positionOf(WorkspaceEntity $workspace, UserEntity $user): ?array
    {
        $settings = $this->settings($workspace);
        $id = $settings['members'][(string) $user->getId()] ?? null;
        foreach ($settings['positions'] as $position) {
            if ($position['id'] === $id) { return ['name' => $position['name'], 'description' => $position['description']]; }
        }

        return null;
    }

    /**
     * Replaces the whole setting. Only the owner writes it; a member, a
     * position or an Agent unknown to the workspace is refused.
     *
     * @param array<string,mixed> $input
     * @param list<string> $agentIds the Agents opened to this workspace
     */
    public function save(WorkspaceEntity $workspace, UserEntity $user, array $input, array $agentIds): array
    {
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new MissionException('workspace_owner_required', 403); }
        $members = [];
        foreach ($workspace->getUsers() as $member) { $members[(string) $member->getId()] = true; }
        $members[(string) $workspace->getOwner()->getId()] = true;

        $positions = [];
        foreach (self::list($input['positions'] ?? []) as $position) {
            $name = trim((string) ($position['name'] ?? ''));
            $description = trim((string) ($position['description'] ?? ''));
            if ($name === '' || mb_strlen($name) > 80 || mb_strlen($description) > 1000) { throw new MissionException('invalid_position', 422); }
            $id = (string) ($position['id'] ?? '');
            $positions[Uuid::isValid($id) ? $id : Uuid::uuid4()->toString()] = ['name' => $name, 'description' => $description];
        }
        $known = static fn (array $ids, array $allowed): array => array_values(array_unique(array_filter(
            array_map('strval', $ids), static fn (string $id): bool => isset($allowed[$id]))));

        $assigned = [];
        foreach (self::list($input['members'] ?? []) as $userId => $positionId) {
            if (!isset($members[(string) $userId]) || !isset($positions[(string) $positionId])) { throw new MissionException('invalid_position', 422); }
            $assigned[(string) $userId] = (string) $positionId;
        }
        $agents = [];
        foreach (self::list($input['agents'] ?? []) as $agentId => $audience) {
            if (!in_array((string) $agentId, $agentIds, true)) { throw new MissionException('agent_not_available', 404); }
            $agents[(string) $agentId] = [
                'positions' => $known(self::list($audience['positions'] ?? []), $positions),
                'users' => $known(self::list($audience['users'] ?? []), $members),
            ];
        }
        $payload = [
            'positions' => array_map(static fn (string $id, array $p): array => ['id' => $id] + $p, array_keys($positions), $positions),
            'members' => $assigned,
            'agents' => $agents,
        ];

        $ws = (string) $workspace->getId();
        $row = $this->store->byKey(self::KIND, $ws, self::KEY)
            ?? $this->store->create(self::KIND, $ws, (string) $user->getId(), self::KEY, self::EMPTY, status: 'active');
        $row['payload'] = $payload;

        return $this->store->save($row)['payload'];
    }

    private static function seesAll(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        return $user->getRole() === Role::ADMIN || $workspace->getOwner()->getId()->equals($user->getId());
    }

    /** @return array<array-key,mixed> */
    private static function list(mixed $value): array
    {
        if (!is_array($value)) { throw new MissionException('invalid_position', 422); }

        return $value;
    }
}
