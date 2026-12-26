<?php

declare(strict_types=1);

namespace AgentWork\Domain;

/**
 * Ce que l'agent a le droit de faire sans redemander.
 *
 * Le mode est choisi par la personne, qui peut en changer pendant le travail
 * (MissionService::inMode). Il est recopié sur chaque opération au moment où
 * elle naît : le changer plus tard n'autorise donc pas après coup une action
 * déjà en attente.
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
    public const PLAN_INSTRUCTIONS = 'Tu travailles en mode plan : tu prépares le travail sans rien modifier, ni '
        . 'envoyer, ni remettre (ce serait refusé). '
        . 'D’abord, prends connaissance de ce dont tu disposes ; ton terminal ne te sert qu’à lire et à calculer. '
        // 26/09 : posées une par une, quatre questions coûtaient quatre allers-retours.
        . 'Ensuite, s’il te manque ce qui changerait le plan (le résultat attendu, un arbitrage) et que tu ne peux pas '
        . 'le trouver, interroge la personne avec ask_user, toutes tes questions en un seul appel, trois au plus ; '
        . 'jamais dans ta réponse finale, qui met fin à la préparation. '
        . 'Enfin, rends un plan complet et court : ce que tu feras, dans quel ordre, avec quels documents et pour '
        . 'quels résultats, les hypothèses que tu prends, sans décision en suspens. La personne l’accepte ou le '
        . 'corrige avant que tu commences.';

    /** Told to an Agent that acts anyway: without the reason, it tried again (17/09). */
    public const PLAN_REFUSAL = 'Mode Planifier : aucune écriture n’est permise dans cette demande. Ne réessaie pas ; '
        . 'présente le plan et indique que la personne peut le faire exécuter en quittant le mode Planifier.';

    /** From the one that leaves the least to the Agent to the one that leaves everything. */
    private const REACH = [self::PLAN, self::MANUAL, self::AUTO, self::ACCEPT_EDITS, self::BYPASS];

    /**
     * Whether the turn under way has to end for the mode chosen since (`session_mode` is the one it began in): to plan
     * instead of doing or the reverse, or to be asked again before a connection writes. Anything else goes on:
     * Portia's own actions each read the mode as they are asked for, the engine's follow at the Agent's next stop.
     */
    public static function cutsShort(array $payload): bool
    {
        $from = $payload['session_mode'] ?? $payload['authorization_mode'] ?? self::DEFAULT;
        $into = $payload['authorization_mode'] ?? self::DEFAULT;
        $isPlan = in_array(self::PLAN, [$from, $into], true);

        return $from !== $into && ($isPlan || !empty($payload['configuration']['mcp_connections'])
            && array_search($into, self::REACH, true) < array_search($from, self::REACH, true));
    }

    /** @throws MissionException */
    public static function accept(mixed $value, string $default = self::DEFAULT): string
    {
        if ($value === null) { return $default; }
        if (!is_string($value) || !in_array($value, self::ALL, true)) {
            throw new MissionException('unsupported_authorization_mode', 422);
        }
        return $value;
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
        // « Requires approval » chosen by the person on a connected app's action: theirs to give,
        // even for a read and whatever the mode (27/10).
        if (($definition['asks'] ?? false) === true) {
            return true;
        }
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
        return $mode === self::AUTO && ($definition['asks'] ?? false) !== true
            && self::requiresApproval($mode, $definition);
    }
}
