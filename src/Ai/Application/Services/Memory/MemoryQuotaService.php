<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\PlanConfig\MemoryConfig;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Combien de souvenirs un utilisateur peut garder, et combien il en a.
 *
 * Au plafond, l'enregistrement REFUSE et le dit. Il n'evince rien
 * silencieusement : oublier sans le dire est exactement la trahison de
 * confiance que ce chantier existe pour eliminer.
 */
class MemoryQuotaService
{
    /** Repli quand aucun forfait n'est attache — cohabite avec MemoryConfig. */
    private const FALLBACK_LIMIT = 200;

    public function __construct(
        private LibraryItemRepositoryInterface $repo,
    ) {
    }

    public function limitFor(?WorkspaceEntity $workspace): int
    {
        $config = $workspace
            ?->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->memory;

        if (!$config instanceof MemoryConfig) {
            return self::FALLBACK_LIMIT;
        }

        return $config->cap();
    }

    /**
     * L'enregistrement automatique peut etre coupe par forfait sans couper la
     * memoire : l'utilisateur garde ses souvenirs et son ecran de gestion, mais
     * l'assistant n'en cree plus de lui-meme.
     */
    public function isAutoSaveEnabled(?WorkspaceEntity $workspace): bool
    {
        $planConfig = $workspace
            ?->getSubscription()
            ?->getPlan()
            ?->getConfig();

        return $planConfig instanceof PlanConfig
            && $planConfig->memory->isEnabled
            && ($planConfig->tools['memory'] ?? false)
            && $planConfig->memory->autoSaveEnabled;
    }

    public function usageFor(UserEntity $user, WorkspaceEntity $workspace): MemoryUsage
    {
        $used = $this->repo
            ->filterByWorkspace($workspace)
            ->filterByUser($user, Visibility::PRIVATE)
            ->filterByType(ItemType::MEMORY)
            ->excludeMetaKey('memory_agent')
            ->count();

        return new MemoryUsage($used, $this->limitFor($workspace));
    }
}
