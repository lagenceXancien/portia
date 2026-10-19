<?php

declare(strict_types=1);

namespace AgentWork\Application;

/**
 * La relecture qui décide à la place de la personne en mode « Décider pour moi ».
 *
 * Contrat séparé pour la même raison que MissionBillingInterface : les services
 * de ce module sont finaux, et la passerelle doit pouvoir être éprouvée sans
 * appeler un modèle.
 */
interface MissionApprovalReviewerInterface
{
    /**
     * @param array<string,mixed> $definition la définition publiée de l'outil
     * @param array<string,mixed> $arguments  ce que le modèle veut en faire
     * @return array{allowed:bool,reason:string,credits:float}
     */
    public function review(array $mission, array $definition, string $name, array $arguments): array;
}
