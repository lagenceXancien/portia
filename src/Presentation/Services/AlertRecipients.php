<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Who else a routine's or a watch's alert goes to (trou n°9): members and teams chosen by its creator.
 * Only workspace members who can read the folder, checked at each sending; someone who left keeps out.
 * Entries are « user:<id> » or « team:<folder id> »; a team means whoever can read that team's folder.
 */
class AlertRecipients
{
    public const MAX = 50;
    public const ENTRY = '/^(user|team):[0-9a-f-]{36}$/';

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderAccessControl $access = new WorkFolderAccessControl(),
    ) {
    }

    /** @return list<string> the well-formed, distinct entries of a form; null when the form is wrong */
    public function entries(mixed $input): ?array
    {
        $entries = $input ?? [];
        $wellFormed = is_array($entries) && array_is_list($entries) && count($entries) <= self::MAX
            && array_filter($entries, static fn ($entry): bool => !is_string($entry)
                || preg_match(self::ENTRY, $entry) !== 1) === [];

        return $wellFormed ? array_values(array_unique($entries)) : null;
    }

    /**
     * The people to tell besides the creator: each once, in the workspace, able to read the folder, not muted.
     *
     * @param list<string> $entries
     * @param list<string> $muted user ids who asked to stop
     * @return list<UserEntity>
     */
    public function people(?WorkFolderEntity $folder, array $entries, array $muted, UserEntity $creator): array
    {
        if ($folder === null || $entries === []) {
            return [];
        }

        $wanted = [];
        foreach ($entries as $entry) {
            $wanted += $this->chosen($folder->getWorkspace(), $entry);
        }

        unset($wanted[(string) $creator->getId()]);

        return array_values(array_filter(
            $wanted,
            fn (UserEntity $member): bool => !in_array((string) $member->getId(), $muted, true)
                && $this->canRead($member, $folder),
        ));
    }

    /**
     * What the « Who is told » picker offers for a folder: its readers, and the teams the viewer sees.
     *
     * @return array{people:list<UserEntity>,teams:list<WorkFolderEntity>}
     */
    public function candidates(WorkFolderEntity $folder, UserEntity $viewer): array
    {
        $workspace = $folder->getWorkspace();
        $people = array_values(array_filter(
            $this->members($workspace),
            fn (UserEntity $member): bool => $this->canRead($member, $folder),
        ));
        $teams = [];
        $teamFolders = $this->folders->filterByWorkspace($workspace)
            ->filterByType(WorkFolderType::TEAM)
            ->filterNotTrashed();
        foreach ($teamFolders as $team) {
            if ($this->canRead($viewer, $team)) {
                $teams[] = $team;
            }
        }

        return ['people' => $people, 'teams' => $teams];
    }

    /** @return array<string,UserEntity> the members an entry names: one person, or whoever reads the team's folder */
    private function chosen(WorkspaceEntity $workspace, string $entry): array
    {
        [$type, $entryId] = explode(':', $entry, 2);
        $team = $type === 'team' ? $this->team($workspace, $entryId) : null;

        return array_filter(
            $this->members($workspace),
            fn (UserEntity $member): bool => $type === 'user'
                ? (string) $member->getId() === $entryId
                : $team !== null && $this->canRead($member, $team),
        );
    }

    /** A routine's folder, if it still exists and is not in the trash. */
    public function folder(?string $folderId): ?WorkFolderEntity
    {
        try {
            $folder = $folderId === null ? null : $this->folders->ofId(new Id($folderId));
        } catch (Throwable) {
            return null;
        }

        return $folder === null || $folder->isTrashed() ? null : $folder;
    }

    /** @return array<string,UserEntity> the workspace's owner and members, by id */
    private function members(WorkspaceEntity $workspace): array
    {
        $members = [(string) $workspace->getOwner()->getId() => $workspace->getOwner()];
        foreach ($workspace->getUsers() as $member) {
            $members[(string) $member->getId()] = $member;
        }

        return $members;
    }

    private function team(WorkspaceEntity $workspace, string $folderId): ?WorkFolderEntity
    {
        try {
            $team = $this->folders->ofId(new Id($folderId));
        } catch (Throwable) {
            return null;
        }

        return $team->getType() === WorkFolderType::TEAM && !$team->isTrashed()
            && $team->getWorkspace()->getId()->equals($workspace->getId()) ? $team : null;
    }

    private function canRead(UserEntity $member, WorkFolderEntity $folder): bool
    {
        return $this->access->isGranted(Permission::WORK_FOLDER_READ, $member, $folder);
    }
}
