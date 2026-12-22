<?php

declare(strict_types=1);

namespace Presentation\Services;

use Access\Application\Services\ResourceMoveService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use DomainException;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * The « Folder » block (08/11): its subfolders made, the folder put in a team. Done as whoever launched,
 * with their rights: what they could not do by hand stops the process. A subfolder already there is kept.
 */
class ProcessFolders
{
    public function __construct(
        private WorkFolderService $service,
        private WorkFolderRepositoryInterface $folders,
        private AccessDecisionService $access,
        private ResourceMoveService $moves,
    ) {
    }

    /**
     * @return array{made: list<string>, team?: string, gained?: int, gained_all?: bool, folder_id?: string,
     *     folder_name?: string} what the step keeps;
     *     « folder_id » is the folder the run opened, where it goes on
     */
    public function apply(array $config, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        // « nom : {Nom du prospect} » (08/12): one folder per launch, found again when the same name comes back.
        $name = trim((string) ($config['name'] ?? ''));
        $opened = $name !== '' && !str_contains($name, '{') ? $this->open($name, $folder, $launcher) : null;
        $folder = $opened ?? $folder;
        $kept = ['made' => $this->subfolders((array) ($config['subfolders'] ?? []), $folder, $launcher)]
            + ($opened === null ? [] : ['folder_id' => (string) $opened->getId(), 'folder_name' => $opened->getName()]);
        $team = trim((string) ($config['team'] ?? ''));
        if ($team !== '') {
            $kept += ['team' => $team] + $this->putIn($team, $folder, $launcher);
        }

        return $kept;
    }

    private function open(string $name, WorkFolderEntity $folder, UserEntity $launcher): WorkFolderEntity
    {
        foreach ($this->folders->filterByParent($folder)->filterNotTrashed() as $child) {
            if (mb_strtolower($child->getName()) === mb_strtolower($name)) {
                return $child;
            }
        }
        if (!$this->access->isGranted(AccessCapability::CREATE_CHILD, $launcher, $folder)) {
            throw new RuntimeException('folder_forbidden');
        }

        $created = $this->service->create($folder->getWorkspace(), WorkFolderType::PROJECT, mb_substr($name, 0, 120), $launcher, parent: $folder);
        $this->access->invalidateCache();

        return $created;
    }

    /** @return list<string> the subfolders made */
    private function subfolders(array $names, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        if ($names === []) {
            return [];
        }
        if (!$this->access->isGranted(AccessCapability::CREATE_CHILD, $launcher, $folder)) {
            throw new RuntimeException('folder_forbidden');
        }
        $there = [];
        foreach ($this->folders->filterByParent($folder)->filterNotTrashed() as $child) {
            $there[] = mb_strtolower($child->getName());
        }
        $made = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if (!in_array(mb_strtolower($name), $there, true)) {
                $this->service->create(
                    $folder->getWorkspace(),
                    WorkFolderType::PROJECT,
                    $name,
                    $launcher,
                    parent: $folder,
                );
                $there[] = mb_strtolower($name);
                $made[] = $name;
            }
        }

        return $made;
    }

    /** @return array{gained?: int, gained_all?: bool} who gains access by it, when someone does */
    private function putIn(string $name, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $team = null;
        $found = $this->folders->filterByWorkspace($folder->getWorkspace())->filterByType(WorkFolderType::TEAM)
            ->filterNotTrashed()->search($name);
        foreach ($found as $candidate) {
            if (mb_strtolower($candidate->getName()) === mb_strtolower($name)) {
                $team = $candidate;
                break;
            }
        }
        if ($team === null) {
            throw new RuntimeException('team_missing');
        }
        if ($folder->getParent()?->getId()->equals($team->getId())) {
            return [];
        }
        try {
            $preview = $this->moves->preview($launcher, $folder, $team);
            $this->moves->move($launcher, $folder, $team, (string) $preview['fingerprint']);
        } catch (DomainException) {
            throw new RuntimeException('team_refused');
        }
        $gained = (array) ($preview['gained'] ?? []);

        return $gained === [] ? [] : ['gained' => count($gained)]
            + (in_array('WORKSPACE', array_column($gained, 'principal_type'), true) ? ['gained_all' => true] : []);
    }
}
