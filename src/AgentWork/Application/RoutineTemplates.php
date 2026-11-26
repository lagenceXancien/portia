<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Les modèles de routine, comme l'onglet « Modèles » des Routines de Claude :
 * l'admin prépare une consigne, un Agent, un rythme et les connecteurs
 * attendus ; une personne l'ouvre, le relit et l'active en un clic.
 */
final class RoutineTemplates
{
    private const KIND = 'routine_template';
    private const SCOPE = 'platform';
    public const ICONS = ['sun', 'mail', 'calendar', 'news', 'chart-line', 'file-text', 'bell', 'world-search', 'list-check', 'message', 'clock', 'robot', 'briefcase', 'users'];

    public function __construct(private MissionStore $store, private ?AgentDefinitions $agents = null) {}

    /** @return list<array<string,mixed>> */
    public function all(bool $archived = false): array
    {
        $templates = [];
        foreach ($this->store->all(self::KIND, self::SCOPE) as $row) {
            if (!$archived && $row['status'] !== 'active') { continue; }
            $templates[] = ['id' => $row['id'], 'status' => $row['status'], 'revision' => $row['revision'], 'created_at' => $row['created_at']] + $row['payload'];
        }
        return $templates;
    }

    /**
     * Ceux qu'un espace peut utiliser : sans Agent imposé, ou avec un Agent
     * ouvert à cet espace et automatisable. With a person, only the Agents opened to them (27/10):
     * a template showed an Agent its launch would refuse.
     */
    public function availableFor(WorkspaceEntity $workspace, ?UserEntity $user = null): array
    {
        $agents = [];
        foreach ($this->agents?->availableFor($workspace, $user) ?? [] as $agent) {
            if (($agent['automation']['enabled'] ?? false) === true) { $agents[$agent['id']] = true; }
        }
        return array_values(array_filter($this->all(), static fn (array $t) => ($t['agent_id'] ?? null) === null || isset($agents[$t['agent_id']])));
    }

    public function save(UserEntity $user, array $input, string $key, ?string $id = null): array
    {
        self::admin($user);
        $payload = self::validate($input);
        if ($id === null) {
            $row = $this->store->create(self::KIND, self::SCOPE, (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: 'active');
        } else {
            $row = $this->row($id);
            $row['payload'] = $payload;
            $row = $this->store->save($row);
        }
        return ['id' => $row['id'], 'status' => $row['status'], 'revision' => $row['revision'], 'created_at' => $row['created_at']] + $row['payload'];
    }

    public function archive(UserEntity $user, string $id): array
    {
        self::admin($user);
        $row = $this->row($id);
        $row['status'] = 'archived';
        $row = $this->store->save($row);
        return ['id' => $row['id'], 'status' => $row['status']];
    }

    private function row(string $id): array
    {
        $row = $this->store->get($id, self::SCOPE);
        if ($row['kind'] !== self::KIND) { throw new MissionException('routine_template_not_found', 404); }
        return $row;
    }

    private static function admin(UserEntity $user): void
    {
        if (!$user->canAdmin(AdminPermission::AGENTS_MANAGE)) { throw new MissionException('admin_required', 403); }
    }

    /** @return array<string,mixed> */
    private static function validate(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $task = trim((string) ($input['task'] ?? ''));
        $agent = trim((string) ($input['agent_id'] ?? ''));
        $icon = (string) ($input['icon'] ?? 'clock');
        $schedule = is_array($input['schedule'] ?? null) ? $input['schedule'] : [];
        $every = (string) ($schedule['every'] ?? 'weekdays');
        $time = (string) ($schedule['time'] ?? '09:00');
        $connectors = $input['connectors'] ?? [];
        if ($name === '' || mb_strlen($name) > 80 || mb_strlen($description) > 240 || $task === '' || mb_strlen($task) > 20000
            || !in_array($icon, self::ICONS, true) || !in_array($every, AgentSchedules::RHYTHMS, true) || $every === 'once'
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
            || !is_array($connectors) || !array_is_list($connectors) || count($connectors) > 20 || array_filter($connectors, static fn ($c) => !is_string($c) || !preg_match('/^[a-z0-9_-]{1,64}$/D', $c))) {
            throw new MissionException('invalid_routine_template', 422);
        }
        $weekday = max(1, min(7, (int) ($schedule['weekday'] ?? 1)));
        // Trou n°11: a monthly or quarterly template keeps its day, 1 to 28 or 0 for the month's last.
        $monthDay = max(0, min(28, (int) ($schedule['month_day'] ?? 1)));
        $monthly = in_array($every, ['month', 'quarter'], true);

        return ['name' => $name, 'description' => $description, 'task' => $task, 'agent_id' => $agent !== '' ? $agent : null, 'icon' => $icon,
            'schedule' => ['every' => $every, 'time' => $time] + ($every === 'week' ? ['weekday' => $weekday] : [])
                + ($monthly ? ['month_day' => $monthDay] : []),
            'connectors' => array_values(array_unique($connectors)), 'notify_only_when' => ($input['notify_only_when'] ?? false) === true];
    }
}
