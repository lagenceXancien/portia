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

    /** @return array{made: list<string>, team?: string} what the step keeps */
    public function apply(array $config, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $kept = ['made' => $this->subfolders((array) ($config['subfolders'] ?? []), $folder, $launcher)];
        $team = trim((string) ($config['team'] ?? ''));
        if ($team !== '') {
            $this->putIn($team, $folder, $launcher);
            $kept['team'] = $team;
        }

        return $kept;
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

    private function putIn(string $name, WorkFolderEntity $folder, UserEntity $launcher): void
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
            return;
        }
        try {
            $preview = $this->moves->preview($launcher, $folder, $team);
            $this->moves->move($launcher, $folder, $team, (string) $preview['fingerprint']);
        } catch (DomainException) {
            throw new RuntimeException('team_refused');
        }
    }
}
