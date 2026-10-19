<?php
declare(strict_types=1);
namespace AgentWork\Application;
use Workspace\Domain\Entities\WorkspaceEntity;
interface MissionBillingInterface
{
    public function reserve(WorkspaceEntity $workspace, array $mission, string $key, float $amount): string;
    public function settle(WorkspaceEntity $workspace, array $mission, float $actual): float;
    public function maintain(WorkspaceEntity $workspace, array $mission): void;
    /**
     * Une tranche de plus, bornée par ce que le solde de l'espace peut encore
     * couvrir, ou null quand il ne reste rien.
     *
     * @return array{id:string,amount:float}|null
     */
    public function extend(WorkspaceEntity $workspace, array $mission, string $key, float $amount): ?array;
}
