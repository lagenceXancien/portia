<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionWorkFolderAccessService
{
    private bool $enforceAccess;

    public function __construct(
        private LibraryItemReadPolicy $libraryItems,
        private ?AccessDecisionService $access = null,
        ?bool $enforceAccess = null,
    ) {
        // Same rule as AccessPolicyMode::current(): only an explicit « shadow » ignores sharing.
        $this->enforceAccess = $enforceAccess
            ?? strtolower(trim((string) env('ACCESS_POLICY_MODE', 'enforce'))) !== 'shadow';
    }

    public function assertCanCreate(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        if (
            !$folder->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->canReadTranscriptionAndCreateChild(
                $transcription,
                $folder,
                $workspace,
                $user,
            )
        ) {
            throw new LibraryItemNotFoundException($transcription->getId());
        }
    }

    public function parentName(WorkFolderEntity $folder, UserEntity $user): string
    {
        // The readable end of the path, e.g. "Client / Project": a folder the
        // user cannot read hides itself and everything above it.
        $names = [];
        foreach (array_reverse($folder->getAncestors()) as $ancestor) {
            if (
                $this->enforceAccess
                && ($this->access === null
                    || !$this->access->isGranted(AccessCapability::READ, $user, $ancestor))
            ) {
                break;
            }
            array_unshift($names, $ancestor->getName());
        }

        return $names === [] ? 'None' : implode(' / ', $names);
    }

    private function canReadTranscriptionAndCreateChild(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): bool {
        if (!$this->enforceAccess) {
            return $this->libraryItems->isGranted($user, $transcription, $workspace);
        }

        return $this->access !== null
            && $this->access->isGranted(AccessCapability::READ, $user, $transcription)
            && $this->access->isGranted(AccessCapability::CREATE_CHILD, $user, $folder);
    }
}
