<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Validation\ValidationException;

/**
 * The statuses of the folders (17/11): one list per workspace, in its order, that every stage set lands in.
 * Built once from what the processes and the folders already said; a name it does not know joins it, never lost.
 * A renamed or removed status keeps its old names as aliases, so a process that still writes them lands right.
 */
final class FolderStatuses
{
    public const KIND = 'folder_status_list';
    public const COLORS = ['gray', 'blue', 'purple', 'orange', 'yellow', 'green', 'red'];
    public const GROUPS = ['open', 'won', 'lost'];
    public const MAX = 40;
    private const KEY = 'folder-statuses';
    private const OWNER = '00000000-0000-0000-0000-000000000000';
    private const OPEN_COLORS = ['gray', 'blue', 'purple', 'orange', 'yellow'];

    public function __construct(private MissionStore $store)
    {
    }

    /** @return list<array{id: string, name: string, color: string, group: string, aliases: list<string>}> */
    public function all(string $workspaceId): array
    {
        return $this->record($workspaceId)['payload']['statuses'];
    }

    /** The name of the status this stage lands in; a name not known yet joins the list. Empty stays empty. */
    public function canonical(string $workspaceId, string $stage): string
    {
        $stage = mb_substr(trim($stage), 0, 60);
        if ($stage === '') {
            return '';
        }
        for ($try = 0;; ++$try) {
            $record = $this->record($workspaceId);
            $found = self::find($record['payload']['statuses'], $stage);
            if ($found !== null) {
                return $found['name'];
            }
            $record['payload']['statuses'] = self::added($record['payload']['statuses'], $stage);
            try {
                $this->store->save($record);

                return $stage;
            } catch (MissionException $error) {
                // Two stages set at once: read the list again, the other one may have added the same name.
                if ($try >= 2) {
                    throw $error;
                }
            }
        }
    }

    /**
     * The list replaced as a whole (order, names, colors, groups). A status that keeps its id under a new name
     * takes its folders along; a removed one hands them to `$moves[its id]` (another status's id) or to none.
     *
     * @param array<string, ?string> $moves
     * @return list<array{id: string, name: string, color: string, group: string, aliases: list<string>}>
     */
    public function replace(string $workspaceId, array $input, array $moves = []): array
    {
        $record = $this->record($workspaceId);
        $before = array_column($record['payload']['statuses'], null, 'id');
        if (count($input) > self::MAX) {
            throw new ValidationException(__('A list holds :count statuses at most.', [':count' => self::MAX]), 'statuses');
        }
        $statuses = [];
        $names = [];
        foreach (array_values($input) as $given) {
            $name = mb_substr(trim((string) ($given['name'] ?? '')), 0, 60);
            $color = (string) ($given['color'] ?? '');
            $group = (string) ($given['group'] ?? '');
            if ($name === '' || isset($names[ProcessTags::plain($name)])) {
                throw new ValidationException(__('Each status needs a name of its own.'), 'statuses');
            }
            if (!in_array($color, self::COLORS, true) || !in_array($group, self::GROUPS, true)) {
                throw new ValidationException(__('Unknown color or group for the status :name.', [':name' => $name]), 'statuses');
            }
            $names[ProcessTags::plain($name)] = true;
            $id = (string) ($given['id'] ?? '');
            $kept = in_array($id, array_column($statuses, 'id'), true) ? null : $before[$id] ?? null;
            $statuses[] = [
                'id' => $kept === null ? self::newId() : $id, 'name' => $name, 'color' => $color, 'group' => $group,
                'aliases' => $kept === null ? [] : [...$kept['aliases'], ...($kept['name'] === $name ? [] : [$kept['name']])],
            ];
        }
        $byId = array_column($statuses, null, 'id');

        // What each old name becomes, for the folders: the new name, its target's, or nothing.
        $becomes = [];
        foreach ($before as $id => $old) {
            if (isset($byId[$id])) {
                $becomes[ProcessTags::plain($old['name'])] = $byId[$id]['name'];
                continue;
            }
            $target = $moves[$id] ?? null;
            if ($target !== null && !isset($byId[$target])) {
                throw new ValidationException(__('The folders of a removed status go to a status of the list.'), 'moves');
            }
            $becomes[ProcessTags::plain($old['name'])] = $target === null ? '' : $byId[$target]['name'];
            if ($target !== null) {
                $at = array_search($target, array_column($statuses, 'id'), true);
                $statuses[$at]['aliases'] = [...$statuses[$at]['aliases'], $old['name'], ...$old['aliases']];
            }
        }

        // An alias never shadows a name of the list, and is kept once.
        foreach ($statuses as $at => $status) {
            $aliases = [];
            foreach ($status['aliases'] as $alias) {
                if (!isset($names[ProcessTags::plain($alias)])) {
                    $aliases[ProcessTags::plain($alias)] ??= $alias;
                }
            }
            $statuses[$at]['aliases'] = array_values($aliases);
        }

        $record['payload']['statuses'] = $statuses;
        $this->store->save($record);
        foreach ($this->store->all(FolderStages::KIND, $workspaceId) as $folder) {
            $new = $becomes[ProcessTags::plain((string) ($folder['payload']['stage'] ?? ''))] ?? null;
            if ($new !== null && $new !== $folder['payload']['stage']) {
                $folder['payload']['stage'] = $new;
                $this->store->save($folder);
            }
        }

        return $statuses;
    }

    /** The workspace's list, built the first time from the stages the processes set and the folders hold. */
    private function record(string $workspaceId): array
    {
        $record = $this->store->byKey(self::KIND, $workspaceId, self::KEY);
        if ($record !== null) {
            return $record;
        }
        $stages = ProcessTemplates::stages((new ProcessTemplates($this->store))->all($workspaceId));
        foreach ($this->store->all(FolderStages::KIND, $workspaceId) as $folder) {
            $stages[] = (string) ($folder['payload']['stage'] ?? '');
        }
        $statuses = [];
        foreach ($stages as $stage) {
            if (trim($stage) !== '' && self::find($statuses, $stage) === null) {
                $statuses = self::added($statuses, mb_substr(trim($stage), 0, 60));
            }
        }

        // Created once: a second request at the same time gets the same record back.
        return $this->store->create(self::KIND, $workspaceId, self::OWNER, self::KEY, ['statuses' => $statuses], null, 'active');
    }

    private static function find(array $statuses, string $stage): ?array
    {
        $plain = ProcessTags::plain($stage);
        foreach ([false, true] as $byAlias) {
            foreach ($statuses as $status) {
                $names = $byAlias ? $status['aliases'] : [$status['name']];
                if (in_array($plain, array_map(ProcessTags::plain(...), $names), true)) {
                    return $status;
                }
            }
        }

        return null;
    }

    /** A new status: won or lost by its name, in green or red, at the end; otherwise open, after the open ones. */
    private static function added(array $statuses, string $name): array
    {
        $plain = ProcessTags::plain($name);
        $group = match (true) {
            preg_match('/gagn|won|signe/', $plain) === 1 => 'won',
            preg_match('/perdu|lost|refus|decline/', $plain) === 1 => 'lost',
            default => 'open',
        };
        $open = array_keys(array_filter($statuses, static fn (array $status): bool => $status['group'] === 'open'));
        $color = ['won' => 'green', 'lost' => 'red'][$group] ?? self::OPEN_COLORS[count($open) % count(self::OPEN_COLORS)];
        $status = ['id' => self::newId(), 'name' => $name, 'color' => $color, 'group' => $group, 'aliases' => []];
        $at = $group === 'open' ? ($open === [] ? 0 : max($open) + 1) : count($statuses);
        array_splice($statuses, $at, 0, [$status]);

        return $statuses;
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(4));
    }
}
