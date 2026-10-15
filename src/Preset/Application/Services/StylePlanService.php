<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Billing\Domain\ValueObjects\PlanConfig\StylesConfig;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Type;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Ce que le forfait de l'espace autorise sur les styles du Studio. */
class StylePlanService
{
    public function __construct(
        private PresetRepositoryInterface $presetRepo,
    ) {
    }

    public function isEnabled(WorkspaceEntity $workspace): bool
    {
        return $this->config($workspace)->isEnabled;
    }

    public function allowsWorkspaceStyles(WorkspaceEntity $workspace): bool
    {
        return $this->config($workspace)->workspaceStylesEnabled;
    }

    public function canCreateStyle(WorkspaceEntity $workspace, UserEntity $user): bool
    {
        $limit = $this->config($workspace)->customStylesLimit;

        return $limit === null || $this->countOwnedStyles($workspace, $user) < $limit;
    }

    public function countOwnedStyles(WorkspaceEntity $workspace, UserEntity $user): int
    {
        return $this->presetRepo
            ->filterByType(Type::STYLE)
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->count();
    }

    private function config(WorkspaceEntity $workspace): StylesConfig
    {
        // Sans abonnement, les valeurs par défaut : un espace d'essai voit la
        // bibliothèque comme les autres.
        return $workspace->getSubscription()?->getPlan()->getConfig()->styles
            ?? new StylesConfig();
    }
}
