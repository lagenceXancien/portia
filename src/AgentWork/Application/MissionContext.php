<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\AuthorizationMode;
use AgentWork\Infrastructure\Anthropic\Profile;
use IntlDateFormatter;

/**
 * What travels with a person's message to an Agent: the date, the mode, the documents, what was said before.
 *
 * An Agent's instructions stay word for word the same all along a conversation, so its engine reads them from its
 * cache instead of paying for them again. Whatever moves is said here, next to the message, and a session that goes
 * on hears again only what changed since the last time.
 */
final class MissionContext
{
    public function __construct(
        private MissionInputs $inputs,
        private ?SavoirFaire $savoirFaire = null,
        private ?MissionAccess $access = null,
        private ?AgentRecall $recall = null,
        private ?AgentInitiative $initiative = null,
        private ?AgentJournal $journal = null,
    ) {
    }

    /**
     * @param array<string,string> $told what this session heard already: a mark per point, a mark per image
     * @return array{text:string,images:list<string>,told:array<string,string>}
     */
    public function block(array $mission, array $told = []): array
    {
        $parts = [self::now($mission), self::interruption($mission)];
        $next = $told;
        // Said once, with the message that opens the work, even when it reads like the one of the work before.
        $next['handover'] = self::mark($mission['id'] . self::handover($mission['payload']));
        if ($next['handover'] !== ($told['handover'] ?? '')) {
            $parts[] = empty($mission['payload']['session_base']['stopped']) ? '' : 'La personne a arrêté ton travail '
                . 'précédent avant sa fin : ne le reprends que si elle le demande.';
            $parts[] = self::handover($mission['payload']);
        }
        foreach ($this->points($mission) as $name => $text) {
            if ($text === '') {
                unset($next[$name]);
                continue;
            }
            // A limit holds for one work: the next one hears its own, even when it is the same.
            $next[$name] = self::mark($text . ($name === 'budget' ? $mission['id'] : ''));
            if ($next[$name] !== ($told[$name] ?? '')) {
                $parts[] = $text;
            }
        }
        $parts[] = $this->remembered($mission, $told, $next);
        $parts[] = self::exchange($mission, $told);
        $next['exchange'] = self::mark((string) ($mission['payload']['conversation_since'] ?? ''));

        $images = array_values(array_filter(
            array_keys($this->inputs->images($mission)),
            static fn (string $image): bool => !isset($told['image:' . $image]),
        ));
        foreach ($images as $image) {
            $next['image:' . $image] = 'shown';
        }

        // What it quotes can hold anything, and must not close the block to speak in the person's name.
        $text = preg_replace('#<(/?)\s*contexte#i', '‹$1contexte', implode("\n\n", array_filter($parts)));

        return ['text' => "<contexte>\n" . $text . "\n</contexte>", 'images' => $images, 'told' => $next];
    }

    /** The whole request in one text, for whoever reads nothing beside it: what came with the words, then the words. */
    public static function request(array $payload): string
    {
        $words = trim((string) ($payload['asked'] ?? '')) ?: $payload['prompt'];

        return trim(self::handover($payload) . "\n\n" . $words);
    }

    /** What the Chat understood when it passed the person's message on, and what came along with that message. */
    private static function handover(array $payload): string
    {
        $part = trim((string) ($payload['asked'] ?? '')) === '' ? '' : 'Le Chat te passe le message de la personne et '
            . 'te confie ceci. Si le message demande aussi autre chose, un autre s’en charge : ' . $payload['prompt'];

        return trim($part . "\n\n" . trim((string) ($payload['notes'] ?? '')));
    }

    /** @return array<string,string> */
    private function points(array $mission): array
    {
        $configuration = $mission['payload']['configuration'] ?? [];

        return [
            'mode' => self::mode($mission['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT)
                . (MissionTools::canAsk($mission) ? '' : ' Personne ne répondra à une question : tranche, et dis '
                    . 'dans ta réponse ce que tu as supposé.')
                . (self::watched($mission) ? '' : "\n" . AgentGuide::UNATTENDED),
            'budget' => self::budget($mission['payload']),
            'documents' => 'Documents de ce travail (le numéro est leur source_index) : '
                . (($list = $this->inputs->listing($mission)) === '' ? 'aucun.' : "\n" . $list),
            'sources' => trim((string) ($configuration['source_instructions'] ?? '')),
            'page' => MissionInputs::pageRules($mission),
            'takes' => $this->inputs->takesMade($mission),
            'savoir_faire' => $this->savoirFaireFor($mission),
            'connections' => self::missingConnections($configuration),
            'colleagues' => $this->initiative?->colleagues($mission) ?? '',
            'undone' => $this->journal?->undone($mission) ?? '',
        ];
    }

    /**
     * What it remembers from other works, each thing said once in a session: again when corrected, and that it no
     * longer holds when erased.
     *
     * @param array<string,string> $told
     * @param array<string,string> $next
     */
    private function remembered(array $mission, array $told, array &$next): string
    {
        $known = $this->recall?->read($mission) ?? [];
        $names = [
            AgentRecall::PERSON => 'De cette personne', AgentRecall::TEAM => 'De l’équipe',
            AgentRecall::PROJECT => 'De ce projet',
        ];
        $said = '';
        $current = [];
        foreach ($known as $scope => $memories) {
            $lines = '';
            foreach ($memories as $memory) {
                $key = $scope . ':' . $memory['id'];
                $current[$key] = self::mark($memory['text']);
                if ($current[$key] !== ($told[$key] ?? '')) {
                    $lines .= "\n- " . $memory['text'] . ' (' . $memory['on'] . ', id ' . $memory['id'] . ')';
                }
            }
            $said .= $lines === '' ? '' : "\n" . $names[$scope] . ' :' . $lines;
        }
        $gone = [];
        foreach (array_keys(array_diff_key($told, $current)) as $key) {
            [$scope, $id] = explode(':', $key, 2) + [1 => ''];
            // A person's memories left out because others joined are still known here, and keep these others out.
            if (isset($known[$scope])) {
                $gone[] = $id;
                unset($next[$key]);
            }
        }
        $next = [...$next, ...$current];

        return trim(($said === '' ? '' : 'Ce que tu as retenu de tes échanges passés. Sers-t’en sans le réciter ; ce '
            . 'que dit la personne aujourd’hui l’emporte.' . $said)
            . ($gone === [] ? '' : "\n\nSouvenirs effacés depuis, à ne plus suivre : " . implode(', ', $gone) . '.'));
    }

    /**
     * The limit the person set, and what it pays for. Not told, the Agent spent all of it on its first fourteen
     * searches (24/12). An automatic budget follows the work: nothing to count.
     */
    private static function budget(array $payload): string
    {
        $tariff = $payload['configuration']['profile']['credits'] ?? [];
        $limit = (int) ($payload['credit_cap'] ?? 0);
        if ($limit < 1 || ($payload['auto_budget'] ?? true) || !isset($tariff['web_search'], $tariff['output'])) {
            return '';
        }

        // 1,000 words are about 1,600 tokens.
        return 'Limite fixée par la personne pour ce travail : ' . $limit . ' crédits. Repères : une recherche web, '
            . 'environ ' . ceil((float) $tariff['web_search']) . ' ; 1 000 mots écrits, environ '
            . ceil(1600 * (float) $tariff['output']) . ' ; et quelques-uns à chaque étape. Va d’abord à ce qui compte '
            . 'le plus, garde de quoi conclure, et dis ce que tu as laissé de côté.';
    }

    /** The connections of the workspace this work goes without: the Agent says so only when it needs one. */
    public static function missingConnections(array $configuration): string
    {
        $missing = self::leftOut($configuration);

        return $missing === [] ? '' : 'Connexions indisponibles pour ce travail : « ' . implode(' », « ', $missing)
            . ' » (à reconnecter dans Réglages › Connexions). '
            . 'Si la demande en a besoin, dis-le à la personne ; sinon, n’en parle pas.';
    }

    /** @return list<string> the applications and servers of this Agent that its work goes without */
    public static function leftOut(array $configuration): array
    {
        return [
            ...($configuration['apps_left_out'] ?? []),
            ...array_column($configuration['mcp_left_out'] ?? [], 'name'),
        ];
    }

    private static function now(array $mission): string
    {
        $zone = (string) ($mission['payload']['timezone'] ?? 'UTC');
        $date = new IntlDateFormatter('fr_FR', IntlDateFormatter::FULL, IntlDateFormatter::SHORT, $zone);

        return 'Nous sommes le ' . $date->format(time()) . ' (' . $zone . ').';
    }

    /** Its turn was cut short for the person: what it was doing is not done, and nobody else will tell it. */
    private static function interruption(array $mission): string
    {
        if (empty($mission['payload']['interrupted'])) {
            return '';
        }
        $team = Profile::hasHelpers($mission['payload']['configuration']['profile'] ?? []);

        return 'Ton travail a été interrompu avant sa fin, à la demande de la personne : une action en cours a pu '
            . 's’arrêter à mi-chemin.'
            . ($team ? ' Tes collaborateurs ont été interrompus aussi : relance ceux dont le résultat te manque.' : '')
            . ' Tiens compte de son message, puis termine ce qui reste à faire, sauf si elle demande autre chose.';
    }

    /** Whether someone waits for this work in front of their screen: an automation or a process step has no one. */
    public static function watched(array $mission): bool
    {
        return in_array($mission['payload']['created_by_trigger'] ?? 'manual', ['manual', 'chat'], true);
    }

    private static function mode(string $mode): string
    {
        return match ($mode) {
            AuthorizationMode::PLAN => AuthorizationMode::PLAN_INSTRUCTIONS,
            AuthorizationMode::MANUAL => 'Mode « Demander mon accord » : les actions qui engagent la personne lui '
                . 'montrent d’abord leur carte « Autoriser » ; le reste se fait sans rien demander.',
            AuthorizationMode::AUTO => 'Mode « Décider pour moi » : une seconde lecture automatique accepte ou refuse '
                . 'tes actions les plus sensibles ; si l’une est refusée, trouve une autre voie ou dis-le.',
            default => 'Mode « Accès complet » : tes actions partent sans confirmation, sauf celles que l’application '
                . 'soumet quand même à un accord. Reste dans ce que la demande couvre.',
        };
    }

    /**
     * A new session hears the conversation so far; one that goes on, only what was said without it.
     *
     * @param array<string,string> $told
     */
    private static function exchange(array $mission, array $told): string
    {
        $since = trim((string) ($mission['payload']['conversation_since'] ?? ''));
        $before = trim((string) ($mission['payload']['configuration']['conversation_context'] ?? ''));
        if ($told === []) {
            return $before === '' ? '' : "Échange précédent dans cette conversation (pour information) :\n" . $before;
        }

        return $since === '' || ($told['exchange'] ?? '') === self::mark($since)
            ? '' : "Dit dans la conversation depuis ton dernier message (pour information) :\n" . $since;
    }

    /**
     * The workspace's savoir-faire the person who launched the work may read, unless the sheet closes documents
     * (lot 7, 15/11).
     */
    private function savoirFaireFor(array $mission): string
    {
        $configuration = $mission['payload']['configuration'] ?? [];
        if (
            $this->savoirFaire === null || $this->access === null
            || (new PortiaAccess(configuration: $configuration))->closes('documents')
        ) {
            return '';
        }
        try {
            [$workspace, $owner] = $this->access->identities($mission);

            $agent = (string) ($configuration['agent_definition_id'] ?? '');

            return trim(SavoirFaire::instructions($this->savoirFaire->readableBy($owner, $workspace, $agent)));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function mark(string $text): string
    {
        return substr(hash('sha256', $text), 0, 16);
    }
}
