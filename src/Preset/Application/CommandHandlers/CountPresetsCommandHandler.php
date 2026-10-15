<?php

declare(strict_types=1);

namespace Preset\Application\CommandHandlers;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Preset\Application\Commands\CountPresetsCommand;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CountPresetsCommandHandler
{
    public function __construct(
        private PresetRepositoryInterface $repo,
        private ?AccessQueryScope $accessScope = null,
    ) {
    }

    public function handle(CountPresetsCommand $cmd): int
    {
        $presets = $this->repo;

        if ($cmd->scope) {
            $presets = $presets->filterByScope($cmd->scope);
        }

        if (
            $cmd->workspace instanceof WorkspaceEntity
            && $cmd->user instanceof UserEntity
            && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            && $this->accessScope !== null
        ) {
            $presets = $presets->filterById(
                $this->accessScope->ids(ResourceType::PRESET, $cmd->user, $cmd->workspace),
            );
            $presets = $cmd->sharedWithWorkspace
                ? $presets->filterByWorkspace($cmd->workspace)->excludeOwnedBy($cmd->user)
                : $presets->filterByWorkspace($cmd->workspace)->filterByUser($cmd->user);
        } elseif ($cmd->sharedWithWorkspace && $cmd->workspace) {
            $presets = $presets->filterSharedWithWorkspace($cmd->workspace);
        } else {
            if ($cmd->workspace) {
                $presets = $presets->filterByWorkspace($cmd->workspace);
            }

            if ($cmd->user) {
                $presets = $presets->filterByUser($cmd->user);
            }
        }

        if ($cmd->status) {
            $presets = $presets->filterByStatus($cmd->status);
        }

        if ($cmd->type) {
            $presets = $presets->filterByType($cmd->type);
        }

        if (is_bool($cmd->isLocked)) {
            $presets = $presets->filterByLock($cmd->isLocked);
        }

        if ($cmd->category) {
            $presets = $presets->filterByCategory($cmd->category);
        }

        if ($cmd->query) {
            $presets = $presets->search($cmd->query);
        }

        if ($cmd->ids) {
            $presets = $presets->filterById($cmd->ids);
        }

        return $presets->count();
    }
}
