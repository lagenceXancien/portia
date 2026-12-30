<?php

declare(strict_types=1);

namespace Presentation\Services;

/**
 * A process written as text with tags (05/11, lot 1): `[Task #ref : label ; who : @Position ; due : 3 days]`.
 * What a tag says is applied as written, never reinterpreted; only the free sentences between tags go
 * to the AI. Tags are read in French or in English, accents and case aside. A block or a setting the
 * engine cannot run yet becomes a « todo » block (drawn in red, launching refused) or a note: never
 * dropped in silence.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 * @SuppressWarnings(PHPMD.ElseExpression)
 */
final class ProcessTags
{
    private const BLOCKS = [
        'tache' => 'task', 'task' => 'task',
        'agent' => 'agent',
        // A direct action in a connected application (08/12): no Agent, the action as written.
        'action' => 'action',
        'validation' => 'approval', 'approval' => 'approval', 'approbation' => 'approval',
        'choix' => 'choice', 'choice' => 'choice', 'decision' => 'choice',
        'designer' => 'designate', 'designate' => 'designate', 'assign' => 'designate',
        'repartir' => 'share', 'distribuer' => 'share', 'share out' => 'share', 'hand out' => 'share',
        // An answer awaited from anyone the process names (19/11): the client, an insurer, a supplier…
        'reponse attendue' => 'client', 'attendre une reponse' => 'client', 'awaited answer' => 'client',
        'avis du client' => 'client', 'client' => 'client', "client's answer" => 'client',
        'prevenir' => 'notify', 'notifier' => 'notify', 'notify' => 'notify',
        'attendre' => 'wait', 'wait' => 'wait',
        'le premier qui arrive' => 'race', 'premier qui arrive' => 'race', 'le premier arrive' => 'race',
        'the first to come' => 'race', 'first to come' => 'race', 'first come' => 'race',
        'en meme temps' => 'together', 'en parallele' => 'together',
        'at the same time' => 'together', 'in parallel' => 'together',
        'si' => 'if', 'if' => 'if',
        'pour chaque' => 'each', 'for each' => 'each',
        'reunion' => 'meeting', 'meeting' => 'meeting',
        'document' => 'document', 'deposer' => 'document',
        'dossier' => 'folder', 'folder' => 'folder',
        'jalon' => 'milestone', 'milestone' => 'milestone',
        'demander' => 'ask', 'ask' => 'ask', 'question' => 'ask',
        'fin' => 'end', 'end' => 'end',
        'depart' => 'start', 'start' => 'start',
        'processus' => 'process', 'process' => 'process',
    ];
    private const KEYS = [
        'qui' => 'who', 'who' => 'who',
        'delai' => 'due', 'due' => 'due', 'echeance' => 'due',
        'agent' => 'agent',
        'consigne' => 'instruction', 'instruction' => 'instruction',
        'plafond' => 'cap', 'cap' => 'cap', 'credit limit' => 'cap',
        'message' => 'message',
        'type' => 'type',
        'description' => 'description',
        'pendant' => 'for', 'duree' => 'for', 'for' => 'for', 'evenement' => 'for', 'event' => 'for',
        'parmi' => 'among', 'among' => 'among',
        'devient' => 'becomes', 'becomes' => 'becomes',
        'relance' => 'remind', 'relancer' => 'remind', 'reminder' => 'remind', 'remind' => 'remind',
        'si retard' => 'late', 'en retard' => 'late', 'if late' => 'late',
        'si pas de reponse' => 'silent', 'sans reponse' => 'silent', 'if no answer' => 'silent',
        'de' => 'from', 'de la part de' => 'from', 'from' => 'from',
        'lance par' => 'launched_by', 'launched by' => 'launched_by',
        'suite' => 'next', 'next process' => 'next',
        'au lancement, demander' => 'ask', 'au lancement demander' => 'ask', 'demander au lancement' => 'ask',
        'ask at launch' => 'ask', 'at launch, ask' => 'ask',
        'phase' => 'phase',
        'facultatif' => 'optional', 'facultative' => 'optional', 'optional' => 'optional',
        'a la demande' => 'on_demand', 'on demand' => 'on_demand',
        'quand' => 'when', "s'ouvre quand" => 'when', 'when' => 'when', 'opens when' => 'when',
        'questions' => 'questions',
        // What an Agent hands to the blocks after it (verrou 2, 07/12): « rend : Statut (Gagné / Perdu), Montant ».
        // The direct action (08/12): « outil : Outlook / OUTLOOK_CREATE_DRAFT ; avec : subject = « Devis {Nom} » ».
        'outil' => 'tool', 'logiciel' => 'tool', 'tool' => 'tool',
        'avec' => 'with', 'with' => 'with',
        'accord' => 'approve', 'demander l\'accord' => 'approve', 'approval' => 'approve', 'ask approval' => 'approve',
        'rend' => 'gives', 'rendre' => 'gives', 'gives' => 'gives', 'returns' => 'gives',
        'modele' => 'template', 'template' => 'template', 'depuis le modele' => 'template',
        'sous-dossiers' => 'subfolders', 'sous dossiers' => 'subfolders', 'subfolders' => 'subfolders',
        // The folder a run opens for itself (08/12): « nom : {Nom du prospect} ».
        'nom' => 'folder_name', 'nom du dossier' => 'folder_name', 'folder name' => 'folder_name', 'name' => 'folder_name',
        'ranger dans' => 'team', 'equipe' => 'team', 'team' => 'team', 'put in' => 'team',
        'compte rendu' => 'report', 'report' => 'report',
        'demarre' => 'starts', 'starts' => 'starts', 'starts when' => 'starts',
        'interdit' => 'forbidden', 'interdits' => 'forbidden', 'forbidden' => 'forbidden', 'sauf' => 'forbidden',
        'attribution' => 'assign', 'assignation' => 'assign', 'assign' => 'assign', 'titulaires' => 'assign', 'holders' => 'assign',
        'delais' => 'working', 'les delais' => 'working', 'deadlines' => 'working',
    ];
    /** Settings that change what a block does: without them the block would do something else. */
    private const CHANGES_MEANING = [
        'seulement si', 'only if',
    ];
    /** The approval types (06/11): one person, one after the other, everyone, the first answer. */
    private const APPROVAL_TYPES = [
        '' => 'one', 'une personne' => 'one', 'un' => 'one', 'simple' => 'one', 'one person' => 'one', 'one' => 'one',
        'single' => 'one',
        'en chaine' => 'chain', 'chaine' => 'chain', 'chain' => 'chain', 'in turn' => 'chain',
        'tous' => 'all', 'toutes les personnes' => 'all', 'tout le monde' => 'all', 'all' => 'all',
        'everyone' => 'all',
        'premier' => 'first', 'la premiere reponse' => 'first', 'premiere reponse' => 'first', 'first' => 'first',
        'first answer' => 'first',
    ];
    /** How a position step is handed to its holders: everyone (default) or one of them. */
    private const ASSIGN_MODES = [
        'tous' => 'all', 'tous les titulaires' => 'all', 'tout le monde' => 'all', 'toutes' => 'all', 'all' => 'all', 'everyone' => 'all',
        'un' => 'one', 'un seul' => 'one', 'une personne' => 'one', "l'un" => 'one', "l'un d'eux" => 'one', 'one' => 'one', 'single' => 'one', 'one person' => 'one',
    ];
    private const LAUNCHER = ['lanceur', 'launcher', 'celui qui lance', 'whoever launches'];
    private const EVENTS = [
        'document' => 'folder.document_added', 'fichier' => 'folder.document_added', 'file' => 'folder.document_added',
        'reunion' => 'meeting.transcribed', 'meeting' => 'meeting.transcribed',
        'tache' => 'task.completed', 'task' => 'task.completed',
        'dossier' => 'folder.created', 'folder' => 'folder.created',
    ];
    private const WORKING = '/\b(?:ouvre{1,2}s?|ouvrables?|working|business)\b/u';
    private const REF = '[\p{L}\p{N}_-]+';
    private const SETTING = '/^([^:«]{1,40}?)\s*:\s*(.*)$/su';
    /** Settings planned for later lots: read as settings, noted, left out. */
    private const LATER_KEYS = ['joindre', 'sur'];
    private const ARROW = '(?:→|->)';
    /** How « Si » compares (07/11), as written, to how it is kept. */
    private const OPERATORS = [
        '=' => '=', '==' => '=', '!=' => '!=', '≠' => '!=', '<>' => '!=', '>=' => '>=', '≥' => '>=',
        '<=' => '<=', '≤' => '<=', '>' => '>', '<' => '<', 'contient' => 'has', 'contains' => 'has',
    ];
    /** A question of the form at launch answered yes or no: « digital oui/non ». */
    private const YES_NO = '#^(.+?)\s*\(?\s*(?:oui\s*/\s*non|yes\s*/\s*no)\s*\)?\s*\??$#iu';

    /** Whether the text holds at least one tag of a block Portia knows or plans. */
    public static function has(string $text): bool
    {
        return preg_match('/\[\s*\p{L}[^\]\n]{0,40}(?:[:#;\]])/u', $text) === 1;
    }

    /**
     * @return array{name: string, description: string, launched_by: list<string>, then: string,
     *     ask: list<array{label: string}>, starts: array<string,mixed>|null, phases: array, working_days: bool,
     *     segments: list<array{step?: array, prose?: string}>, notes: list<array{level: string, text: string}>}
     */
    public static function read(string $text): array
    {
        $read = [
            'name' => '', 'description' => '', 'launched_by' => [], 'then' => '', 'ask' => [], 'starts' => null,
            'phases' => [], 'working_days' => false,
            'segments' => [], 'notes' => [],
        ];
        $prose = '';
        foreach (self::phased(self::pieces($text), $read) as $piece) {
            if (isset($piece['prose'])) {
                $prose .= $piece['prose'];
                continue;
            }
            if (self::says($prose)) {
                $read['segments'][] = ['prose' => trim($prose)];
            }
            $prose = '';
            $step = self::step($piece['tag'], $piece['then'], $read);
            if ($step !== null) {
                // « The first to come » (06/11): the block, then the blocks it holds, each a step of its own.
                $children = $step['children'] ?? [];
                unset($step['children']);
                foreach ([$step, ...$children] as $one) {
                    $read['segments'][] = ['step' => $one];
                }
            }
        }
        if (self::says($prose)) {
            $read['segments'][] = ['prose' => trim($prose)];
        }

        return $read;
    }

    /** Free text worth reading: a word of three letters at least, not a stray « @ » or bracket. */
    private static function says(string $prose): bool
    {
        return preg_match('/\p{L}{3}/u', $prose) === 1;
    }

    /** Lower case, no accents, straight apostrophes: how names and keys are compared. */
    public static function plain(string $text): string
    {
        return strtr(mb_strtolower(trim($text)), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i',
            'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'œ' => 'oe',
            '’' => "'",
        ]);
    }

    /**
     * A question or a result as a {tag} names it (08/12): « Brief (document) » is read as {Brief}. What sits in
     * brackets at the end only says what kind of answer it is.
     */
    public static function key(string $label): string
    {
        return self::plain((string) preg_replace('/\s*\([^()]*\)\s*\??$/u', '', trim($label)) ?: $label);
    }

    /** « 3 jours », « 2 weeks », « 4 h »: [days, hours], or null when it is not a length of time. */
    public static function duration(string $text): ?array
    {
        return self::length($text);
    }

    /**
     * Several delays in a row, « 3 jours, 7 jours, puis 14 jours » (11/11): the days between two reminders.
     * One delay alone is not a rhythm; a piece that is not a length of time gives none.
     *
     * @return list<int>
     */
    public static function rhythm(string $text): array
    {
        $pieces = array_values(array_filter(array_map(
            static fn (string $piece): string => trim((string) preg_replace('/^(?:apres|after)\s+/u', '', trim($piece))),
            preg_split('/,|\bpuis\b|\bthen\b/u', self::plain($text)) ?: [],
        )));
        if (count($pieces) < 2) {
            return [];
        }
        $plan = [];
        foreach ($pieces as $piece) {
            $length = self::duration($piece);
            if ($length === null || $length[0] < 1) {
                return [];
            }
            $plan[] = min(365, $length[0]);
        }

        return array_slice($plan, 0, 6);
    }

    /** Whether a length of time is said in working days: « ouvrés », « ouvrables », « working ». */
    public static function working(string $text): bool
    {
        return preg_match(self::WORKING, self::plain($text)) === 1;
    }

    private static function length(string $text): ?array
    {
        $units = [
            'jours?' => [1, 0], 'j' => [1, 0], 'days?' => [1, 0], 'd' => [1, 0],
            'semaines?' => [7, 0], 'weeks?' => [7, 0], 'mois' => [30, 0], 'months?' => [30, 0],
            'heures?' => [0, 1], 'h' => [0, 1], 'hours?' => [0, 1],
        ];
        // « 5 jours ouvrés », « 1 semaine ouvrée » (11/11): a working week is five days, a month twenty-one.
        $working = self::working($text);
        $plain = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace(self::WORKING, '', self::plain($text))));
        if ($working) {
            $units = ['semaines?' => [5, 0], 'weeks?' => [5, 0], 'mois' => [21, 0], 'months?' => [21, 0]] + $units;
        }
        foreach ($units as $unit => [$days, $hours]) {
            if (preg_match('/^(\d{1,3})\s*' . $unit . '$/u', $plain, $match)) {
                $count = (int) $match[1];

                return [$count * $days + intdiv($count * $hours, 24), ($count * $hours) % 24];
            }
        }

        return null;
    }

    /**
     * The text cut into free prose and top-level tags, with the arrow that may follow a tag on its line.
     *
     * @return list<array{prose: string}|array{tag: string, then: string}>
     */
    private static function pieces(string $text): array
    {
        $pieces = [];
        $chars = mb_str_split($text);
        $count = count($chars);
        $prose = '';
        for ($index = 0; $index < $count; ++$index) {
            if ($chars[$index] !== '[') {
                $prose .= $chars[$index];
                continue;
            }
            $end = self::closing($chars, $index);
            if ($end === null) {
                $prose .= implode('', array_slice($chars, $index));
                break;
            }
            $pieces[] = ['prose' => $prose];
            $prose = '';
            $tag = implode('', array_slice($chars, $index + 1, $end - $index - 1));
            $rest = implode('', array_slice($chars, $end + 1, 80));
            $then = '';
            if (preg_match('/^[ \t]*' . self::ARROW . '\s*#(' . self::REF . ')/u', $rest, $match)) {
                $then = $match[1];
                $end += mb_strlen($match[0]);
            }
            $pieces[] = ['tag' => $tag, 'then' => $then];
            $index = $end;
        }
        $pieces[] = ['prose' => $prose];

        return $pieces;
    }

    /**
     * « Phase » (07/11): `[Phase : Recommandation [Tâche : …] [Validation : …]]` groups blocks under a name.
     * It is not a block: each block it holds is read on its own, with « phase : Recommandation ». A phase
     * inside another keeps its own name.
     */
    private static function phased(array $pieces, array &$read): array
    {
        $out = [];
        foreach ($pieces as $piece) {
            $tag = $piece['tag'] ?? '';
            if (!preg_match('/^\s*phase\s*:\s*([^\[;]*)(;[^\[]*)?(\[.*)?$/isu', $tag, $match)) {
                $out[] = $piece;
                continue;
            }
            $name = trim($match[1]);
            $settings = trim($match[2] ?? '', " \t\n;");
            if ($settings !== '') {
                self::phaseSettings($name, $settings, $read);
            }
            $inner = self::phased(self::pieces($match[3] ?? ''), $read);
            $last = null;
            foreach ($inner as $index => $one) {
                if (isset($one['tag'])) {
                    $own = str_contains($one['tag'], '[') || preg_match('/;\s*phase\s*:/iu', $one['tag']) === 1;
                    if ($name !== '' && !$own) {
                        $inner[$index]['tag'] .= ' ; phase : ' . $name;
                    }
                    $last = $index;
                }
            }
            if ($last === null) {
                self::warn($read, __('The phase “:name” holds no block: left out.', [':name' => $name]));
            } elseif ($piece['then'] !== '' && $inner[$last]['then'] === '') {
                $inner[$last]['then'] = $piece['then'];
            }
            array_push($out, ...$inner);
        }

        return $out;
    }

    /** A phase's « délai » and « si retard » (08/11); any other setting is left out, and said. */
    private static function phaseSettings(string $name, string $settings, array &$read): void
    {
        $phase = ['name' => $name, 'due_days' => 0];
        foreach (array_filter(array_map('trim', explode(';', $settings))) as $setting) {
            [$key, $value] = array_map('trim', array_pad(explode(':', $setting, 2), 2, ''));
            $key = self::KEYS[self::plain($key)] ?? '';
            if ($key === 'due') {
                $phase['due_days'] = (self::duration($value) ?? [0])[0];
                $read['working_days'] = $read['working_days'] || self::working($value);
            } elseif ($key === 'late') {
                $whom = (string) preg_replace('/^' . self::ARROW . '/u', '', $value);
                $phase['late_who'] = self::launched([trim(ltrim(trim($whom), '@'))])[0];
            } else {
                self::warn($read, __('The setting “:key” of a phase is not built yet: left out.', [':key' => $setting]));
            }
        }
        if ($phase['due_days'] > 0) {
            $read['phases'][] = $phase;
        }
    }

    /** « dans 2 jours à 16 h », « demain 9 h » (08/11): a meeting's date from the block's start. */
    private static function meetingDate(string $value): ?array
    {
        $plain = self::plain($value);
        $days = match (true) {
            (bool) preg_match('/(?:dans|in)\s+(\d{1,2})\s*(?:jours?|days?)/u', $plain, $count) => (int) $count[1],
            (bool) preg_match('/\b(?:demain|tomorrow)\b/u', $plain) => 1,
            (bool) preg_match("/\\b(?:aujourd'hui|le jour meme|today)\\b/u", $plain) => 0,
            default => null,
        };
        $hour = preg_match('/(\d{1,2})\s*h\b|(\d{1,2})\s*(?:am|pm)/u', $plain, $clock) === 1 ? (int) ($clock[1] ?: $clock[2]) : 10;

        return $days === null ? null : ['days' => min(60, $days), 'hour' => min(23, $hour)];
    }

    /** Where the tag opened at $start closes, nested tags and « quoted text » aside. */
    private static function closing(array $chars, int $start): ?int
    {
        $depth = 0;
        $quoted = false;
        $count = count($chars);
        for ($index = $start; $index < $count; ++$index) {
            $char = $chars[$index];
            if ($char === '«' || $char === '»') {
                $quoted = $char === '«';
            } elseif (!$quoted && $char === '[') {
                ++$depth;
            } elseif (!$quoted && $char === ']' && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }

    /** @SuppressWarnings(PHPMD.ExcessiveMethodLength) */
    private static function step(string $tag, string $then, array &$read): ?array
    {
        $raw = '[' . $tag . ']' . ($then !== '' ? ' → #' . $then : '');
        $parts = self::split($tag);
        if (!preg_match('/^\s*([^:#]+?)\s*(?:#(' . self::REF . '))?\s*(?::\s*(.*))?$/su', array_shift($parts), $head)) {
            return self::todo($raw, trim($tag), '', $then, [], __('This tag could not be read.'), $read);
        }
        $title = trim($head[1]);
        $ref = $head[2] ?? '';
        $label = trim($head[3] ?? '');
        $type = self::BLOCKS[self::plain($title)] ?? null;
        if ($type === 'each') {
            $inside = (string) preg_replace('/^[^:\[]*:/u', '', $tag, 1);

            return self::each($raw, [$title, $ref, $then], $inside, $read);
        }
        if ($type === 'race' || $type === 'together') {
            // The blocks inside may be split by « ; » too: read all that follows the first « : ».
            $inside = (string) preg_replace('/^[^:\[]*:/u', '', $tag, 1);

            return self::race($type, $raw, [$title, $ref, $then], $inside, $read);
        }
        // « ["a"] » in a value, files[0].name: brackets, not blocks (29/12).
        if (self::has((string) preg_replace('/«[^»]*»/u', '', $tag))) {
            $why = __('“:tag” holds other blocks: not built yet.', [':tag' => $title]);

            return self::todo($raw, $title, $ref, $then, [], $why, $read);
        }
        $setting = [];
        if ($label !== '' && preg_match(self::SETTING, $label, $setting) && self::isKey($setting[1])) {
            array_unshift($parts, $label);
            $label = '';
        }
        $step = ['id' => $ref, 'type' => $type, 'label' => self::unquote($label), 'then' => $then, 'tag' => $raw];
        $branches = [];
        $todo = $type === null ? __('The block “:tag” is not built yet.', [':tag' => $title]) : null;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // « si refus → #x » (11/11): the third answer of the client, a refusal; « si échec → #x » (verrou 6,
            // 08/12): the way any block takes when it cannot go on.
            $answer = '/^(?:si|if)\s+(oui|non|yes|no|refus\p{L}*|[ée]chec|fail\p{L}*)\s*' . self::ARROW . '\s*#(' . self::REF . ')$/iu';
            $named = '/^(?:si|if)\s+«\s*(.+?)\s*»\s*(?:' . self::ARROW . '\s*#(' . self::REF . '))?$/su';
            if (preg_match($answer, $part, $match)) {
                $said = mb_strtolower($match[1]);
                $step[match (true) {
                    in_array($said, ['oui', 'yes'], true) => 'yes',
                    in_array($said, ['non', 'no'], true) => 'no',
                    in_array($said, ['echec', 'échec'], true) || str_starts_with($said, 'fail') => 'failed',
                    default => 'refused',
                }] = $match[2];
            } elseif (preg_match('/^' . self::ARROW . '\s*#(' . self::REF . ')$/u', $part, $match)) {
                $step['then'] = $match[1];
            } elseif (preg_match($named, $part, $match)) {
                $branches[] = [$match[1], $match[2] ?? ''];
            } elseif (preg_match(self::SETTING, $part, $match)) {
                // « message : « … » → #fin » (08/12): the arrow ends the block, it is no part of the message.
                if (preg_match('/^(.*?)\s*' . self::ARROW . '\s*#(' . self::REF . ')$/su', $match[2], $end)) {
                    [$match[2], $step['then']] = [$end[1], $end[2]];
                }
                $todo ??=self::setting($step, $match[1], self::unquote($match[2]), $title, $read);
            } else {
                self::warn($read, __('“:part” in “:tag” was not understood: left out.', [
                    ':part' => $part, ':tag' => $title,
                ]));
            }
        }
        if ($type === 'process') {
            $read['name'] = $step['label'];
            $read['description'] = $step['description'] ?? $read['description'];
            // The head (07/11): who may launch it, and the process that starts at its end.
            $read['launched_by'] = $step['launched_by'] ?? $read['launched_by'];
            $read['then'] = $step['next'] ?? $read['then'];
            $read['ask'] = $step['ask'] ?? $read['ask'];
            $read['starts'] = $step['starts'] ?? $read['starts'];
            $read['working_days'] = $read['working_days'] || ($step['working_days'] ?? false);

            return null;
        }
        if ($type === 'start') {
            return null;
        }
        if ($type === 'if') {
            // « If » (07/11): `[Si : {digital} = oui ; si oui → #a ; si non → #b]`; an answer without its
            // arrow goes on to the block written next.
            $step['condition'] = self::condition($step['label']);
            $todo ??= $step['condition'] === null
                ? __('“:tag” needs a condition, written {information} = value.', [':tag' => $title])
                : null;
        } elseif ($type === 'choice') {
            // A choice is its named answers (05/11): each « si « … » » is a button with its arrow.
            $step['branches'] = $branches;
            if (count($branches) < 2) {
                $todo ??= __('“:tag” needs at least two answers, written if « … ».', [':tag' => $title]);
            }
        } elseif ($type === 'designate' && (empty($step['among']) || ($step['becomes'] ?? '') === '')) {
            // A designation offers people and names the role it fills (05/11).
            $todo ??= __('“:tag” needs « among : » and « becomes : ».', [':tag' => $title]);
        } elseif (!empty($step['others']) && self::cannotHaveOthers($type, $step)) {
            $todo ??= $type === 'approval'
                ? __('“:tag” has several people: say how they answer with « type : ».', [':tag' => $title])
                : __('Several people in “who” is not built yet.');
        } elseif ($branches !== [] && $type !== null) {
            $todo ??= __('Several named answers (“:tag”) are not built yet.', [':tag' => $title]);
        }
        if ($todo !== null) {
            return self::todo($raw, $title, $ref, $step['then'], $branches, $todo, $read, $step['label']);
        }
        if ($type === 'folder' && ($step['name'] ?? '') === '' && preg_match('/\{[^{}\n]{1,60}\}/u', (string) $step['label']) === 1) {
            $step['name'] = mb_substr(trim((string) $step['label']), 0, 120);
        }

        return $type === 'wait' ? self::waited($step, $raw, $title, $read) : $step;
    }

    /**
     * « The first to come » holds the blocks it waits for, each a tag of its own with its arrow (06/11):
     * `[Le premier qui arrive : [Attendre : un document ajouté] → #signe ; [Attendre : 7 jours] → #relance]`.
     * A block without an arrow goes on to the block written after the whole tag.
     * « At the same time » (07/11) is written the same way, `[En même temps : attendre toutes [..] [..]]`:
     * its blocks end where they are, and the block written after the tag waits for all of them.
     * « attendre la première » makes it a « first to come ».
     *
     * @param array{0: string, 1: string, 2: string} $head the title, the mark and the arrow after the tag
     */
    private static function race(string $type, string $raw, array $head, string $inside, array &$read): array
    {
        [$title, $ref, $then] = $head;
        static $count = 0;
        $group = $ref !== '' ? $ref : 'race-' . ++$count;
        $label = '';
        $children = [];
        foreach (self::pieces($inside) as $piece) {
            if (isset($piece['prose'])) {
                $label .= $children === [] ? trim($piece['prose'], " \t\n\r;") : '';
                continue;
            }
            $child = self::step($piece['tag'], $piece['then'], $read);
            if ($child === null) {
                continue;
            }
            unset($child['children']);
            $child['id'] = $child['id'] !== '' ? $child['id'] : $group . '-' . count($children);
            $child['in_race'] = $group;
            $children[] = $child;
        }
        $waits = '/^\s*(?:attendre|wait for)\s*:?\s*(toutes?|tous|all|la premi[eè]re|le premier|the first)\b[\s;:]*/iu';
        if ($type === 'together' && preg_match($waits, $label, $match)) {
            $type = preg_match('/^(?:toutes?|tous|all)$/iu', $match[1]) ? 'together' : 'race';
            $label = (string) preg_replace($waits, '', $label);
        }
        if (count($children) < 2) {
            $why = __('“:tag” holds the blocks it waits for, at least two, each written as a tag inside it.', [
                ':tag' => $title,
            ]);

            return self::todo($raw, $title, $ref, $then, [], $why, $read, self::unquote($label));
        }

        return [
            'id' => $group, 'type' => $type, 'label' => self::unquote($label),
            'then' => $type === 'together' ? $then : '', 'tag' => $raw,
            'rivals' => array_column($children, 'id'), 'children' => $children,
        ];
    }

    /**
     * « For each » (08/11): `[Pour chaque : {candidats} ; en même temps [..] [..]]`. The blocks inside follow
     * one another for each item; « à la suite » takes the items one after the other.
     *
     * @param array{0: string, 1: string, 2: string} $head the title, the mark and the arrow after the tag
     */
    private static function each(string $raw, array $head, string $inside, array &$read): array
    {
        [$title, $ref, $then] = $head;
        static $count = 0;
        $group = $ref !== '' ? $ref : 'each-' . ++$count;
        $words = '';
        $children = [];
        foreach (self::pieces($inside) as $piece) {
            if (isset($piece['prose'])) {
                $words .= $children === [] ? $piece['prose'] : '';
                continue;
            }
            $child = self::step($piece['tag'], $piece['then'], $read);
            if ($child === null) {
                continue;
            }
            unset($child['children']);
            $child['id'] = $child['id'] !== '' ? $child['id'] : $group . '-' . count($children);
            $child['in_each'] = $group;
            $children[] = $child;
        }
        $list = preg_match('/\{([^{}\n]{1,60})\}/u', $words, $match) ? trim($match[1]) : '';
        if ($list === '' || $children === []) {
            // The braces stay out of the sentence: a translation keeps them, only the word inside changes (19/11).
            $why = __('“:tag” needs a :list answered at launch, and the blocks it repeats written inside it.', [
                ':tag' => $title,
                ':list' => '{' . p__('process-tag', 'list') . '}',
            ]);

            return self::todo($raw, $title, $ref, $then, [], $why, $read, trim($words, " \t\n;"));
        }
        $inTurn = preg_match('/suite|l.un apr[eè]s l.autre|one after|in turn|one by one/iu', $words) === 1;
        // « dès que 3 sont finis » (08/11): the process goes on once so many items are over.
        $enough = preg_match('/(?:d[eè]s que|as soon as|once)\s+(\d+)/iu', $words, $found) === 1 ? (int) $found[1] : 0;

        return [
            'id' => $group, 'type' => 'each', 'label' => '{' . $list . '}', 'then' => $then, 'tag' => $raw,
            'list' => $list, 'mode' => $inTurn ? 'one_by_one' : 'together', 'enough' => $enough,
            'body' => array_column($children, 'id'), 'children' => $children,
        ];
    }

    /** Several people in « who »: told by a Notify block, or approving by a type (06/11). */
    private static function cannotHaveOthers(?string $type, array $step): bool
    {
        // 07/11: a task, a choice or a designation for several people gives a task to each.
        $each = ['notify', 'task', 'choice', 'designate', 'meeting', 'document', 'present', 'ask'];

        return !in_array($type, $each, true) && ($type !== 'approval' || ($step['mode'] ?? 'one') === 'one');
    }

    /**
     * Reads one `key : value` into the step; returns why the block cannot run, if it cannot.
     *
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    private static function setting(array &$step, string $key, string $value, string $title, array &$read): ?string
    {
        $written = trim($key);
        $plainKey = self::plain($key);
        if (in_array($plainKey, self::CHANGES_MEANING, true)) {
            return __('The setting “:key” is not built yet.', [':key' => $written]);
        }
        $key = self::KEYS[$plainKey] ?? null;
        $names = array_values(array_filter(array_map(
            static fn (string $name): string => trim(ltrim(trim($name), '@')),
            // « et » / « and » part two names only before an « @ »: a name may hold the word itself
            // (« Head of Growth and Strategy », 11/11).
            preg_split('/,|\s(?:et|and)\s+(?=@)/u', $value) ?: [],
        )));
        // The settings of an Action (08/12) mean nothing elsewhere: said, left out, as before.
        if (in_array($key, ['tool', 'with', 'approve'], true) && ($step['type'] ?? '') !== 'action') {
            $key = null;
        }
        switch ($key) {
            case 'who':
                // Several names (06/11): for an approval of a given type, checked once the tag is read.
                $whos = self::launched($names);
                $step['who'] = array_shift($whos) ?? '';
                $step['others'] = $whos;
                break;
            case 'assign':
                $assign = self::ASSIGN_MODES[self::plain($value)] ?? null;
                if ($assign !== null) {
                    $step['assign'] = $assign;
                } else {
                    self::warn($read, __('“:value” is not a known position assignment: all holders will receive the step.', [':value' => $value]));
                }
                break;
            case 'among':
                $step['among'] = self::launched($names);
                break;
            case 'becomes':
                $step['becomes'] = $names[0] ?? '';
                break;
            case 'due':
                $length = self::duration($value);
                $step['due_days'] = $length === null ? 0 : $length[0];
                // Said once in working days, the whole process counts them (11/11).
                $read['working_days'] = $read['working_days'] || self::working($value);
                if ($length === null) {
                    self::warn($read, __('“:value” is not a length of time: no due date.', [':value' => $value]));
                }
                break;
            case 'agent':
                $step['agent'] = $names[0] ?? '';
                break;
            case 'instruction':
                $step['instruction'] = $value;
                break;
            case 'cap':
                $step['credit_cap'] = (float) preg_replace('/[^\d.]/', '', $value);
                break;
            case 'message':
                $step['message'] = $value;
                break;
            case 'description':
                $step['description'] = $value;
                break;
            case 'launched_by':
                $step['launched_by'] = $names;
                break;
            case 'working':
                $step['working_days'] = self::working($value);
                break;
            case 'phase':
                $step['phase'] = mb_substr($value, 0, 60);
                break;
            case 'optional':
            case 'on_demand':
                // « facultatif : oui », « à la demande : oui » (08/11).
                $step[$key] = !preg_match('/^(non|no)\b/u', self::plain($value));
                break;
            case 'when':
                if (($step['type'] ?? '') === 'meeting' && self::meetingDate($value) !== null) {
                    $step['meet'] = self::meetingDate($value);
                    break;
                }
                // « quand : document ajouté » (08/11): an event of the folder opens the step.
                $step['when'] = null;
                foreach (self::EVENTS as $word => $event) {
                    if (preg_match('/\b' . $word . '/u', self::plain($value))) {
                        $step['when'] = $event;
                        break;
                    }
                }
                if ($step['when'] === null) {
                    unset($step['when']);
                    self::warn($read, __('“:value” is not an event of the folder: the step opens at once.', [':value' => $value]));
                }
                break;
            case 'template':
                // « modèle : Brief de projet » (08/11): an Editor model, by its title.
                $step['template'] = trim($value, " «»\"'");
                break;
            case 'questions':
                // « questions : Candidats, budget validé oui/non » (08/11).
                $step['questions'] = self::questions($value);
                break;
            case 'gives':
                // An action hands on fields of its answer (08/12): « rend : Id du brouillon = id ».
                // files[0].name, as AIs write it, is files.0.name (29/12).
                $step['gives'] = ($step['type'] ?? '') === 'action'
                    ? self::fields((string) preg_replace('/\[(\d+)\]/', '.$1', $value), ',')
                    : self::questions($value);
                break;
            case 'tool':
                // « Outlook / OUTLOOK_CREATE_DRAFT » (08/12): the application, then its action.
                [$app, $action] = array_pad(array_map('trim', preg_split('#\s*[/›>]\s*#u', $value, 2) ?: []), 2, '');
                $step['tool'] = ['app' => $app, 'action' => $action];
                break;
            case 'with':
                $step['with'] = array_column(self::fields($value, '|'), 'path', 'label');
                break;
            case 'approve':
                $step['approve'] = !preg_match('/^(non|no)\b/u', self::plain($value));
                break;
            case 'folder_name':
                $step['name'] = mb_substr(trim($value), 0, 120);
                break;
            case 'subfolders':
                $step['subfolders'] = array_values(array_filter(array_map('trim', explode(',', $value))));
                break;
            case 'team':
                $step['team'] = trim(ltrim(trim($value), '@'));
                break;
            case 'report':
                // A meeting's report is written on its own once it is transcribed (08/11).
                break;
            case 'next':
                $step['next'] = $value;
                break;
            case 'ask':
                $step['ask'] = self::questions($value);
                break;
            case 'starts':
                $step['starts'] = self::starts($value, $read);
                break;
            case 'for':
                $step['wait_for'] = $value;
                break;
            case 'remind':
                // « tous les 3 jours », « every 2 days », « 3 jours → @lanceur » (06/11).
                [$every, $whom] = array_pad(preg_split('/' . self::ARROW . '/u', $value, 2) ?: [], 2, '');
                $every = (string) preg_replace(
                    '/^(?:tous les|toutes les|chaque|every|each)\s+/u',
                    '',
                    self::plain($every),
                );
                $read['working_days'] = $read['working_days'] || self::working($every);
                // « 3 jours, 7 jours, puis 14 jours » (11/11): one reminder after each delay, then no more.
                $plan = self::rhythm($every);
                if ($plan !== []) {
                    $step['remind_plan'] = $plan;
                } else {
                    $length = self::duration($every) ?? (in_array($every, ['jour', 'day'], true) ? [1, 0] : null);
                    if ($length === null || $length[0] < 1) {
                        self::warn($read, __('“:value” is not a number of days: no reminder.', [':value' => $value]));
                        break;
                    }
                    $step['remind_days'] = $length[0];
                }
                $whom = trim(ltrim(trim((string) $whom), '@'));
                if ($whom !== '') {
                    $step['remind_who'] = self::launched([$whom])[0];
                }
                break;
            case 'from':
                // Whose answer is awaited (19/11): as the person writes it, « l’assureur », « le client ».
                $step['from'] = mb_substr(trim($value), 0, 60);
                break;
            case 'silent':
                // « si pas de réponse : approuvée / modifications demandées / attendre » (08/11).
                $said = self::plain($value);
                $step['silent'] = match (true) {
                    (bool) preg_match('/^(oui|yes|approuve|accept)/u', $said) => 'yes',
                    (bool) preg_match('/^(refus|reject|decline)/u', $said) => 'refused',
                    (bool) preg_match('/^(non|no\b|modif|change)/u', $said) => 'no',
                    (bool) preg_match('/^(attendre|wait)/u', $said) => '',
                    default => null,
                };
                if ($step['silent'] === null) {
                    unset($step['silent']);
                    self::warn($read, __('“:value” is not a way on: the answer is waited for.', [':value' => $value]));
                }
                break;
            case 'late':
                $whom = (string) preg_replace('/^' . self::ARROW . '/u', '', trim($value));
                $step['late_who'] = self::launched([trim(ltrim(trim($whom), '@'))])[0];
                break;
            case 'forbidden':
                $step['forbidden'] = self::launched($names);
                break;
            case 'type':
                $step['mode'] = self::APPROVAL_TYPES[self::plain($value)] ?? null;
                if ($step['mode'] === null) {
                    return __('The approval type “:value” is not built yet.', [':value' => $value]);
                }
                break;
            default:
                self::warn($read, __('The setting “:key” of “:tag” is not built yet: left out.', [
                    ':key' => $written, ':tag' => $title,
                ]));
        }

        return null;
    }

    /** @return list<string> the names, « lanceur » written as @launcher */
    private static function launched(array $names): array
    {
        return array_map(
            static fn (string $name): string => in_array(self::plain($name), self::LAUNCHER, true)
                ? '@launcher'
                : $name,
            $names,
        );
    }

    /**
     * The form at launch (07/11): « nom du prospect, secteur, digital oui/non ». A question ending in
     * « oui/non » is answered yes or no; the others with words.
     *
     * @return list<array{label: string, type: string}>
     */
    /**
     * `name = value` pairs (08/12), parted by `$by` outside « quoted text »: an action's fields, or what it hands on.
     *
     * @return list<array{label:string,path:string}>
     */
    private static function fields(string $value, string $by): array
    {
        $kept = [];
        foreach (preg_split('/' . preg_quote($by, '/') . '(?![^«]*»)/u', $value) ?: [] as $pair) {
            [$name, $written] = array_pad(explode('=', $pair, 2), 2, null);
            $name = trim((string) $name, " \t\n{}");
            if ($name !== '') {
                $kept[] = ['label' => $name, 'path' => self::unquote(trim($written ?? $name))];
            }
        }

        return $kept;
    }

    private static function questions(string $value): array
    {
        $questions = [];
        // Commas part the questions, never the choices written between brackets.
        foreach (preg_split('/[,;](?![^()]*\))/u', $value) ?: [] as $question) {
            $question = trim($question, " \t\n{}");
            $yesNo = preg_match(self::YES_NO, $question, $match) === 1;
            $label = trim($yesNo ? $match[1] : $question);
            // « Date de livraison (date) » (11/11): a day picked on a calendar.
            if (!$yesNo && preg_match('#^(.+?)\s*\(\s*date\s*\)\s*\??$#iu', $question, $dated)) {
                $questions[] = ['label' => trim($dated[1]), 'type' => 'date'];
                continue;
            }
            // « Secteur (Banque / Retail / Santé) » (11/11): a list of choices.
            if (!$yesNo && preg_match('#^(.+?)\s*\(\s*([^()]*[/|][^()]*)\)\s*\??$#u', $question, $listed)) {
                $options = array_values(array_filter(array_map('trim', preg_split('#[/|]#u', $listed[2]) ?: [])));
                if (count($options) >= 2) {
                    $questions[] = ['label' => trim($listed[1]), 'type' => 'choice', 'options' => $options];
                    continue;
                }
            }
            if ($label !== '') {
                $questions[] = ['label' => $label, 'type' => $yesNo ? 'yesno' : 'text'];
            }
        }

        return $questions;
    }

    /** A wait reads its label: a length of time, or an event of the folder. */
    private static function waited(array $step, string $raw, string $title, array &$read): array
    {
        $what = $step['wait_for'] ?? $step['label'];
        $length = self::duration($what);
        if ($length !== null) {
            return $step + ['days' => $length[0], 'hours' => $length[1]];
        }
        $plain = self::plain($what);
        foreach (self::EVENTS as $word => $event) {
            if (preg_match('/\b' . $word . '/u', $plain)) {
                if (preg_match('/\b(dans|in)\b/u', $plain)) {
                    self::warn($read, __(
                        '“:label” waits in the whole folder: a precise sub-folder is not built yet.',
                        [':label' => $what],
                    ));
                }

                return $step + ['event' => $event];
            }
        }

        $why = __('Waiting for “:label” is not built yet.', [':label' => $what]);

        return self::todo($raw, $title, $step['id'], $step['then'], [], $why, $read, $what);
    }

    private static function todo(
        string $raw,
        string $title,
        string $ref,
        string $then,
        array $branches,
        string $why,
        array &$read,
        string $label = '',
    ): array {
        $read['notes'][] = ['level' => 'todo', 'text' => $why];

        return [
            'id' => $ref, 'type' => 'todo', 'label' => $label !== '' ? $label : $title, 'title' => $title,
            'tag' => $raw, 'then' => $then, 'branches' => $branches, 'why' => $why,
        ];
    }

    private static function warn(array &$read, string $text): void
    {
        $read['notes'][] = ['level' => 'warn', 'text' => $text];
    }

    private static function isKey(string $key): bool
    {
        $plain = self::plain($key);

        return isset(self::KEYS[$plain]) || in_array($plain, self::CHANGES_MEANING, true)
            || in_array($plain, self::LATER_KEYS, true);
    }

    /** `;` outside « quoted text » and outside nested tags. */
    private static function split(string $tag): array
    {
        $parts = [''];
        $quoted = false;
        $depth = 0;
        foreach (mb_str_split($tag) as $char) {
            if ($char === '«' || $char === '»') {
                $quoted = $char === '«';
            } elseif (!$quoted && $char === '[') {
                ++$depth;
            } elseif (!$quoted && $char === ']') {
                --$depth;
            } elseif (!$quoted && $depth === 0 && $char === ';') {
                $parts[] = '';
                continue;
            }
            $parts[count($parts) - 1] .= $char;
        }

        return $parts;
    }

    /**
     * « démarre : quand un projet est créé » (07/11): what starts the process alone. « à la main »:
     * nothing. A folder named (« dans RH ») is not built yet: said, and every folder counts.
     */
    private static function starts(string $value, array &$read): ?array
    {
        $plain = self::plain($value);
        $has = static fn (string $pattern): bool => preg_match('/\b(?:' . $pattern . ')/u', $plain) === 1;
        if ($has('main|hand')) {
            return null;
        }
        // At its call address (08/12), as n8n's webhook: « par adresse d'appel, sur Prospects », « par un formulaire, sur … ».
        if ($has('appel|formulaire|webhook|call')) {
            if (preg_match('/\b(?:sur|on)\s+(.+)$/iu', $value, $target) !== 1) {
                self::warn($read, __('“:value” says no folder (« sur … »): it is launched by hand.', [':value' => $value]));

                return null;
            }

            return ['event' => 'call', 'on' => trim($target[1], " \t\n/«»\"'")];
        }
        // On a date (08/11): « le 01/12/2026, sur RH / Paie »,
        // « chaque mois à partir du 01/12/2026 à 14:30, sur Paie ».
        $date = preg_match('#(\d{1,2})/(\d{1,2})/(\d{4})#', $value, $day) === 1
            ? sprintf('%04d-%02d-%02d', $day[3], $day[2], $day[1])
            : (preg_match('/\d{4}-\d{2}-\d{2}/', $value, $iso) === 1 ? $iso[0] : null);
        $every = $has('chaque mois|tous les mois|every month')
            ? 'month'
            : ($has('chaque semaine|toutes les semaines|every week') ? 'week' : null);
        if ($date !== null || $every !== null) {
            // The hour (30/12), « à 14:30 » or « à 14 h 30 »: written before the folder, whose name may hold one.
            $hour = '/,?\s*\b(?:à|at)\s+(\d{1,2})\s*(?:h|:)\s*(\d{2})?(?=\s*(?:,|$))/iu';
            $time = preg_match($hour, $value, $clock) === 1
                ? ['time' => sprintf('%02d:%02d', $clock[1], $clock[2] ?? 0)] : [];
            // « on 01/12/2026, on Payroll »: the second « on » is the folder's.
            $place = '/\b(?:sur|on)\s+(?!\d{1,2}\/\d|\d{4}-\d)(.+)$/iu';
            if (preg_match($place, (string) preg_replace($hour, '', $value, 1), $target) !== 1) {
                self::warn($read, __('“:value” says no folder (« sur … »): it is launched by hand.', [':value' => $value]));

                return null;
            }

            return [
                'event' => 'schedule', 'at' => $date ?? date('Y-m-d'), 'every' => $every ?? '',
                'on' => trim($target[1], " \t\n/«»\"'"),
            ] + $time;
        }
        $starts = match (true) {
            $has('document|fichier|file') => ['event' => 'folder.document_added', 'folder_type' => ''],
            $has('reunion|meeting') => ['event' => 'meeting.transcribed', 'folder_type' => ''],
            $has('dossier|folder|client|projet|project') => [
                'event' => 'folder.created',
                'folder_type' => $has('projet|project|client') ? 'top' : '',
            ],
            default => null,
        };
        if ($starts === null) {
            $why = __('“:value” is not something a process starts on: it is launched by hand.', [':value' => $value]);
            self::warn($read, $why);
        } elseif (preg_match('/\b(?:dans|in)\s+(.+)$/iu', $value, $inside) === 1) {
            // « quand un document arrive dans RH / Fiches de poste » (08/11).
            $starts['in'] = trim($inside[1], " \t\n/«»\"'");
        }

        return $starts;
    }

    /** « {durée du contrat} ≥ 6 mois »: the information, how it is compared, and the value. */
    private static function condition(string $text): ?array
    {
        $pattern = '/^\{\s*([^{}]{1,60}?)\s*\}\s*(==|!=|<>|>=|<=|[=≠≥≤<>]|contient|contains)\s*(.*)$/iu';
        if (!preg_match($pattern, trim($text), $match)) {
            return null;
        }
        $operator = self::OPERATORS[mb_strtolower($match[2])];

        return ['question' => $match[1], 'op' => $operator, 'value' => self::unquote($match[3])];
    }

    private static function unquote(string $value): string
    {
        $value = trim($value);

        return preg_match('/^«\s*(.*?)\s*»$/su', $value, $match) ? $match[1] : $value;
    }
}
