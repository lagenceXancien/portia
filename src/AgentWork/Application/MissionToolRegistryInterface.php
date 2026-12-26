<?php
declare(strict_types=1);
namespace AgentWork\Application;
interface MissionToolRegistryInterface
{
    public function definitions(array $mission): array;
    public function definition(array $mission, string $name): array;
    /** Ce que l'action coûtera, réservé dans le plafond avant de l'exécuter. */
    public function estimate(array $mission, string $name, array $arguments): float;
    public function validate(array $mission, string $name, array $arguments): void;
    /** Throws what makes this action impossible, before anyone is asked to allow it. */
    public function check(array $mission, string $name, array $arguments): void;
    public function approvalContext(array $mission, string $name, array $arguments): array;
    public function execute(array $mission, string $name, array $arguments, string $operationId = ''): array;
}
