<?php

declare(strict_types=1);

namespace AgentWork\Domain;

/**
 * Ce que l'agent a le droit de faire sans redemander.
 *
 * Le mode est choisi par la personne, figé sur la demande à sa création, et
 * recopié sur chaque opération au moment où elle naît : le changer plus tard
 * ne peut donc pas autoriser après coup une action déjà en attente.
 *
 * Il ne remplace ni `read_only` ni `preauthorized`, qui restent des propriétés
 * de l'outil publié : une lecture n'a jamais demandé d'accord, et un outil
 * pré-autorisé par l'administration non plus.
 */
final class AuthorizationMode
{
    /** Une relecture automatique décide à la place de la personne. */
    public const AUTO = 'auto';
    /** Toujours demander avant toute modification. */
    public const MANUAL = 'manual';
    /**
     * Accepter automatiquement toutes les modifications.
     *
     * N'est plus proposé : l'écran montre les trois modes de Codex. La valeur
     * reste acceptée pour les demandes et les assistants qui la portent déjà.
     */
    public const ACCEPT_EDITS = 'accept_edits';
    /** Produire un plan avant toute modification. */
    public const PLAN = 'plan';
    /** Tout passe. */
    public const BYPASS = 'bypass';

    /**
     * Comme chez Codex, dont le mode par defaut demande avant de modifier.
     * Une demande qui ne dit rien de son mode est donc la plus prudente.
     */
    public const DEFAULT = self::MANUAL;

    /** @var list<string> */
    public const ALL = [self::AUTO, self::MANUAL, self::ACCEPT_EDITS, self::PLAN, self::BYPASS];

    /** Les modes qu'un Agent peut proposer, dans l'ordre de l'écran. */
    public const OFFERED = [self::MANUAL, self::AUTO, self::BYPASS, self::PLAN];

    /**
     * Les modes qui peuvent immobiliser une demande en attendant quelqu'un.
     * Un automatisme part sans personne devant l'écran : il ne les accepte pas.
     */
    public const BLOCKING = [self::MANUAL, self::PLAN, self::AUTO];

    /**
     * Ce qu'un automatisme prend quand sa configuration ne dit rien.
     *
     * Personne ne le regarde : il n'attend rien et ne pose pas de question.
     */
    public const UNATTENDED_DEFAULT = self::BYPASS;

    /**
     * Refuser les écritures ne suffit pas : sans le dire, l'agent les tente,
     * les voit refusées et rend compte d'un échec au lieu d'un plan.
     */
    public const PLAN_INSTRUCTIONS = 'Tu travailles en mode plan, en trois temps. '
        . 'D’abord, prends connaissance de ce dont tu disposes, sans rien modifier. '
        . 'Ensuite, interroge la personne avec l’outil ask_user : ce qu’elle attend vraiment, '
        . 'à quoi elle reconnaîtra que c’est réussi, ce qui est hors sujet, et les arbitrages qu’il faut trancher. '
        // 26/09 : posées une par une, quatre questions coûtaient quatre allers-retours ;
        // la carte du chat les présente ensemble, comme chez Atoms.
        . 'Pose toutes tes questions en une fois, trois au plus, dans un seul appel à ask_user (la première dans question et options, les autres dans more_questions), puis attends les réponses ; ne suppose pas ce que tu peux demander. '
        // 26/09 : une question écrite dans la réponse finale clôt le travail sans réponse possible.
        . 'Une question se pose toujours avec ask_user, jamais dans ta réponse : une question écrite en réponse finale met fin au travail sans que la personne puisse y répondre. '
        . 'Enfin seulement, rends un plan d’action complet : ce que tu ferais, dans quel ordre, '
        . 'avec quels documents et quels résultats attendus, sans laisser de décision en suspens. '
        . 'N’effectue aucune modification, aucun envoi et aucune écriture — toute tentative sera refusée.';

    /** @throws MissionException */
    public static function accept(mixed $value, string $default = self::DEFAULT): string
    {
        if ($value === null) { return $default; }
        if (!is_string($value) || !in_array($value, self::ALL, true)) {
            throw new MissionException('unsupported_authorization_mode', 422);
        }
        return $value;
    }

    /**
     * Whether a connector tool set to « ask » may run without its card.
     * Only when a person chose to let everything through: a routine runs
     * in bypass too, but nobody chose anything for this run, so the tool
     * is left out instead of being allowed in their name.
     */
    public static function letsAskedToolsRun(string $mode, bool $unattended): bool
    {
        return !$unattended && in_array($mode, [self::BYPASS, self::ACCEPT_EDITS], true);
    }

    /** @throws MissionException */
    public static function acceptUnattended(mixed $value): string
    {
        $mode = self::accept($value, self::UNATTENDED_DEFAULT);
        if (in_array($mode, self::BLOCKING, true)) {
            throw new MissionException('unattended_mode_forbidden', 422);
        }
        return $mode;
    }

    /**
     * Le mode « Plan » : l'agent rend un plan, il ne modifie rien. L'outil de
     * lecture reste disponible, tout le reste est refusé avec sa raison.
     */
    public static function refusesWrites(string $mode, array $definition): bool
    {
        return $mode === self::PLAN && ($definition['read_only'] ?? false) !== true;
    }

    /**
     * Faut-il demander avant d'exécuter cette action ?
     *
     * `sensitive` est posé par l'administration sur l'outil publié : c'est la
     * seule différence entre « Auto » et « Accepter les modifications ».
     */
    /**
     * Ce mode accepte-t-il d’être interrompu par une question ?
     *
     * C'est la seule chose qui separe « Accepter les modifications » de
     * « Ignorer les permissions » : le premier laisse l'agent demander laquelle
     * on veut, le second ne s’arrête jamais et tranche seul.
     */
    public static function allowsElicitation(string $mode): bool
    {
        return $mode !== self::BYPASS;
    }

    public static function requiresApproval(string $mode, array $definition): bool
    {
        if (($definition['read_only'] ?? false) === true || ($definition['preauthorized'] ?? false) === true) {
            return false;
        }
        return match ($mode) {
            self::MANUAL => true,
            self::AUTO => ($definition['sensitive'] ?? false) === true,
            default => false,
        };
    }

    /**
     * Qui décide de cette action : une relecture automatique, ou la personne ?
     *
     * C'est toute la différence entre « Demander mon accord » et « Décider pour
     * moi » : le second ne laisse pas passer, il remplace le demandeur.
     */
    public static function usesReviewer(string $mode, array $definition): bool
    {
        return $mode === self::AUTO && self::requiresApproval($mode, $definition);
    }
}
