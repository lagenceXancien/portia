<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Who sees which Agent in a workspace (trou n°3, 22/10). The owner names the
 * positions, gives each member one, and opens each Agent to positions or
 * people, or to a whole team: whoever reads the team's folder (26/10). An Agent the owner
 * has not set stays hidden from the members.
 * The owner and the admins who manage the Agents always see every Agent.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) a team is a folder, read through the folders' own rules
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity) one place for who may use an Agent, and the positions it reads
 */
final class AgentAudience
{
    /**
     * Who makes and changes the processes (decision of 20/11): the owner, and whoever the owner opens it to, kept as
     * an Agent's audience is (everyone, positions, people, teams) under this key.
     */
    public const PROCESS_MAKERS = '~processes';
    private const KIND = 'agent_audience';
    private const KEY = 'settings';
    private const EMPTY = ['positions' => [], 'members' => [], 'agents' => []];

    public function __construct(
        private MissionStore $store,
        private ?WorkFolderRepositoryInterface $folders = null,
        private ?WorkFolderAccessControl $access = null,
    ) {
    }

    /**
     * @return array{
     *     positions: list<array{id:string,name:string,description:string}>,
     *     members: array<string,string|list<string>>,
     *     agents: array<string,array{all?:bool,positions:list<string>,users:list<string>,teams?:list<string>}>
     * }
     */
    public function settings(WorkspaceEntity $workspace): array
    {
        $row = $this->store->byKey(self::KIND, (string) $workspace->getId(), self::KEY);

        return array_replace(self::EMPTY, $row['payload'] ?? []);
    }

    /**
     * The positions a person holds (11/11): one, kept as it always was, or several, kept as a list.
     *
     * @param array<string,mixed> $members
     * @return list<string>
     */
    public static function held(array $members, string $userId): array
    {
        $held = $members[$userId] ?? [];

        return array_values(array_filter(array_map('strval', is_array($held) ? $held : [$held])));
    }

    /** An admin whose role reads the Agents: admin.agents.view (admin roles, lot 4). */
    public function reader(UserEntity $user): bool
    {
        return $user->canAdmin(AdminPermission::AGENTS_VIEW);
    }

    /** An admin whose role manages the Agents: admin.agents.manage (admin roles, lot 4). */
    public function administrator(UserEntity $user): bool
    {
        return $user->canAdmin(AdminPermission::AGENTS_MANAGE);
    }

    public function allows(WorkspaceEntity $workspace, UserEntity $user, string $agentId): bool
    {
        if ($this->administrator($user) || $this->owns($workspace, $user)) {
            return true;
        }
        $settings = $this->settings($workspace);
        $audience = $settings['agents'][$agentId] ?? null;
        if ($audience === null) {
            return false;
        }
        if (($audience['all'] ?? false) === true) {
            return true;
        }
        $userId = (string) $user->getId();
        $held = self::held($settings['members'], $userId);

        return in_array($userId, $audience['users'], true)
            || array_intersect($held, $audience['positions']) !== []
            || $this->inTeam($workspace, $user, $audience['teams'] ?? []);
    }

    /** Whether this person makes and changes the workspace's processes: the owner, or whoever the owner allowed. */
    public function makesProcesses(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        return $this->allows($workspace, $user, self::PROCESS_MAKERS);
    }

    /** @return list<array{id:string,name:string}> the workspace's teams the owner may open an Agent to */
    public function teams(WorkspaceEntity $workspace): array
    {
        if ($this->folders === null) {
            return [];
        }
        $teams = [];
        $found = $this->folders->filterByWorkspace($workspace)
            ->filterByType(WorkFolderType::TEAM)
            ->filterNotTrashed();
        foreach ($found as $team) {
            $teams[] = ['id' => (string) $team->getId(), 'name' => $team->getName()];
        }

        return $teams;
    }

    /** @param list<string> $teamIds */
    private function inTeam(WorkspaceEntity $workspace, UserEntity $user, array $teamIds): bool
    {
        // Without the real folder rules, a bare control reads « member of the workspace »: refuse instead (27/10).
        if ($this->access === null) {
            return false;
        }
        foreach ($teamIds as $teamId) {
            $team = $this->team($workspace, $teamId);
            if ($team !== null && $this->access->isGranted(Permission::WORK_FOLDER_READ, $user, $team)) {
                return true;
            }
        }

        return false;
    }

    /** A team of this workspace, still there; null for one deleted since. */
    private function team(WorkspaceEntity $workspace, string $teamId): ?WorkFolderEntity
    {
        try {
            $team = $this->folders?->ofId(new Id($teamId));
        } catch (Throwable) {
            return null;
        }

        return $team !== null && $team->getType() === WorkFolderType::TEAM && !$team->isTrashed()
            && $team->getWorkspace()->getId()->equals($workspace->getId()) ? $team : null;
    }

    /**
     * The workspace's positions and who holds them, for an Agent to address the right person
     * (Yves, 21/10: « the Agents read the positions and act by position »). Empty without positions.
     */
    public function directory(WorkspaceEntity $workspace): string
    {
        $settings = $this->settings($workspace);
        $people = [];
        foreach ([$workspace->getOwner(), ...iterator_to_array($workspace->getUsers(), false)] as $member) {
            $name = $member->getFirstName()->value . ' ' . $member->getLastName()->value;
            $people[(string) $member->getId()] = trim($name);
        }
        $lines = [];
        foreach (array_slice($settings['positions'], 0, 30) as $position) {
            $holders = array_filter(
                array_keys($settings['members']),
                static fn (int|string $userId): bool => in_array(
                    $position['id'],
                    self::held($settings['members'], (string) $userId),
                    true,
                ),
            );
            $names = array_filter(array_map(static fn ($userId) => $people[(string) $userId] ?? '', $holders));
            $lines[] = '- « ' . $position['name'] . ' »'
                . ($position['description'] !== '' ? ' : ' . mb_substr($position['description'], 0, 300) : '')
                . ' — ' . ($names === [] ? 'no one yet' : implode(', ', array_slice($names, 0, 15)));
        }

        return implode("\n", $lines);
    }

    /** @return null|array{name:string,description:string} */
    public function positionOf(WorkspaceEntity $workspace, UserEntity $user): ?array
    {
        $settings = $this->settings($workspace);
        $held = self::held($settings['members'], (string) $user->getId());
        $mine = array_values(array_filter(
            $settings['positions'],
            static fn (array $position): bool => in_array($position['id'], $held, true),
        ));
        if ($mine === []) {
            return null;
        }

        // Several positions (11/11) read as one: their names side by side, what each does one after the other.
        return [
            'name' => implode(' · ', array_column($mine, 'name')),
            'description' => implode("\n", array_filter(array_column($mine, 'description'))),
        ];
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
        if (!$this->owns($workspace, $user)) {
            throw new MissionException('workspace_owner_required', 403);
        }
        $members = [(string) $workspace->getOwner()->getId() => true];
        foreach ($workspace->getUsers() as $member) {
            $members[(string) $member->getId()] = true;
        }
        $positions = self::positions(self::list($input['positions'] ?? []));
        $teams = array_fill_keys(array_column($this->teams($workspace), 'id'), true);
        $payload = [
            'positions' => array_values($positions),
            'members' => self::assignments(self::list($input['members'] ?? []), $members, $positions),
            'agents' => self::audiences(self::list($input['agents'] ?? []), [...$agentIds, self::PROCESS_MAKERS], $members, $positions, $teams),
        ];

        $workspaceId = (string) $workspace->getId();
        $owner = (string) $user->getId();
        $row = $this->store->byKey(self::KIND, $workspaceId, self::KEY)
            ?? $this->store->create(self::KIND, $workspaceId, $owner, self::KEY, self::EMPTY, status: 'active');
        $row['payload'] = $payload;

        return $this->store->save($row)['payload'];
    }

    private function owns(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        return $workspace->getOwner()->getId()->equals($user->getId());
    }

    /** @return array<string,array{id:string,name:string,description:string}> */
    private static function positions(array $input): array
    {
        $positions = [];
        foreach ($input as $position) {
            $name = trim((string) ($position['name'] ?? ''));
            $description = trim((string) ($position['description'] ?? ''));
            if ($name === '' || mb_strlen($name) > 80 || mb_strlen($description) > 1000) {
                throw new MissionException('invalid_position', 422);
            }
            // The screen names a new position itself, so that a member can be given it in the same save.
            $positionId = (string) ($position['id'] ?? '');
            if (!preg_match('/^[a-z0-9-]{8,64}$/D', $positionId)) {
                $positionId = bin2hex(random_bytes(16));
            }
            $positions[$positionId] = ['id' => $positionId, 'name' => $name, 'description' => $description];
        }

        return $positions;
    }

    /**
     * The positions of each member (11/11): one is kept as a word, as before; several as a list.
     *
     * @return array<string,string|list<string>>
     */
    private static function assignments(array $input, array $members, array $positions): array
    {
        $assigned = [];
        foreach ($input as $userId => $held) {
            $held = array_values(array_unique(array_map('strval', is_array($held) ? $held : [$held])));
            if (!isset($members[(string) $userId]) || count($held) > 8) {
                throw new MissionException('invalid_position', 422);
            }
            foreach ($held as $positionId) {
                if (!isset($positions[$positionId])) {
                    throw new MissionException('invalid_position', 422);
                }
            }
            if ($held !== []) {
                $assigned[(string) $userId] = count($held) === 1 ? $held[0] : $held;
            }
        }

        return $assigned;
    }

    /** @return array<string,array{all:bool,positions:list<string>,users:list<string>,teams:list<string>}> */
    private static function audiences(
        array $input,
        array $agentIds,
        array $members,
        array $positions,
        array $teams,
    ): array {
        $agents = [];
        foreach ($input as $agentId => $audience) {
            if (!in_array((string) $agentId, $agentIds, true)) {
                throw new MissionException('agent_not_available', 404);
            }
            $agents[(string) $agentId] = [
                // « Tous les membres », present and future (22/10).
                'all' => ($audience['all'] ?? false) === true,
                'positions' => self::known(self::list($audience['positions'] ?? []), $positions),
                'users' => self::known(self::list($audience['users'] ?? []), $members),
                'teams' => self::known(self::list($audience['teams'] ?? []), $teams),
            ];
        }

        return $agents;
    }

    /** @return list<string> the ids of $allowed found in $ids */
    private static function known(array $ids, array $allowed): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', $ids),
            static fn (string $known): bool => isset($allowed[$known]),
        )));
    }

    /** @return array<array-key,mixed> */
    private static function list(mixed $value): array
    {
        if (!is_array($value)) {
            throw new MissionException('invalid_position', 422);
        }

        return $value;
    }
}
