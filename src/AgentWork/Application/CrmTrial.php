<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Persistence\MissionStore;
use InvalidArgumentException;

/**
 * A trial CRM (pilot « Nouveau prospect », 14/11): what an agency's CRM offers an Agent (find a company even
 * written otherwise, create it and its contact, move its deal, note its dates, mark it lost with a reason),
 * served as an MCP server and connected to a workspace like any other. When the real CRM is connected, the
 * instruction stays: only the connection changes. One record per company, per workspace; nothing else reads it.
 */
final class CrmTrial
{
    public const KIND = 'crm_trial_company';
    public const SALE_TYPES = ['paid_reco', 'production', 'free_reco', 'tender'];
    public const STATUSES = ['open', 'won', 'lost', 'standby'];
    public const MILESTONES = [
        'contact', 'first_mail', 'brief_received', 'quote_sent', 'quote_approved', 'reco_sent', 'reco_approved',
        'follow_up', 'bu_entry', 'lost',
    ];
    /** The agency's reasons for a lost prospect (prospect workflow v3, 12/11): the person picks one, as in its file. */
    public const LOST_REASONS = [
        'Hors de nos services', 'Pas de brief reçu', 'Appel d’offres non retenu', 'Appel d’offres décliné', 'Budget', 'Idée',
        'Hors brief', 'Hiérarchie', 'Concurrent retenu', 'Projet annulé ou reporté', 'Sans réponse', 'Autre',
    ];
    /** Legal forms and filler words that make the same company look different. */
    private const NOISE = ['sa', 'sas', 'sasu', 'sarl', 'eurl', 'snc', 'ltd', 'inc', 'llc', 'group', 'groupe', 'holding', 'the', 'le', 'la', 'les', 'et', 'and', 'ci', 'cote', 'ivoire'];

    public function __construct(private MissionStore $store)
    {
    }

    /** The key a workspace's MCP connection sends as « Bearer »: tied to the workspace and the platform's secret. */
    public static function token(string $workspaceId): string
    {
        $secret = (string) env('AGENT_WORK_MCP_SECRET', '');
        if (strlen($secret) < 32) {
            throw new \RuntimeException('crm_trial_secret_required');
        }

        return hash_hmac('sha256', 'crm-trial:' . $workspaceId, $secret);
    }

    /**
     * In the agency's words, with a title and whether it only reads (14/11): the workspace's connector page groups
     * them into reads and writes, so the reads are allowed in one click, and nobody reads « search_companies ».
     *
     * @return list<array<string,mixed>>
     */
    public static function tools(): array
    {
        $id = ['type' => 'string', 'description' => 'L’identifiant de la société, donné par search_companies ou create_company.'];
        $tool = static fn (string $name, string $title, bool $reads, string $description, array $properties, array $required = []): array => [
            'name' => $name, 'title' => $title, 'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['title' => $title, 'readOnlyHint' => $reads, 'destructiveHint' => false, 'idempotentHint' => $reads, 'openWorldHint' => false],
        ];

        return [
            $tool('search_companies', 'Chercher une société', true, 'Trouve les sociétés déjà dans le CRM, même écrites autrement (forme juridique, accents, espaces), avec ce qu’on a fait avec chacune : étape, statut, type de vente, dates, raison de perte. À appeler avant de créer une société.', [
                'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 120],
            ], ['query']),
            $tool('get_company', 'Lire une société', true, 'Lit une société : sa fiche, ses contacts, sa vente, ses dates et son historique.', ['company_id' => $id], ['company_id']),
            $tool('create_company', 'Créer une société', false, 'Crée une société. Refusé si le même nom existe déjà ; si search_companies a trouvé une société proche, ne crée qu’après que la personne a dit que c’est une autre société (confirmed_different).', [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160],
                'sector' => ['type' => 'string', 'maxLength' => 120],
                'size' => ['type' => 'string', 'maxLength' => 60],
                'channel' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Comment le prospect est arrivé (recommandation, site, événement…).'],
                'contacted_at' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$'],
                'sale_type' => ['type' => 'string', 'enum' => self::SALE_TYPES, 'description' => 'paid_reco recommandation payante, production (logo, charte…), free_reco recommandation offerte, tender appel d’offres.'],
                'confirmed_different' => ['type' => 'boolean'],
            ], ['name']),
            $tool('upsert_contact', 'Ajouter ou compléter un contact', false, 'Ajoute ou met à jour un contact de la société, reconnu par son e-mail ou son nom. Il faut au minimum le prénom, le nom, et un e-mail ou un téléphone.', [
                'company_id' => $id,
                'first_name' => ['type' => 'string', 'maxLength' => 80], 'last_name' => ['type' => 'string', 'maxLength' => 80],
                'role' => ['type' => 'string', 'maxLength' => 120], 'phone' => ['type' => 'string', 'maxLength' => 40],
                'email' => ['type' => 'string', 'maxLength' => 160],
            ], ['company_id']),
            $tool('update_deal', 'Faire avancer la vente', false, 'Change la vente de la société : son étape (texte libre, comme l’agence la nomme), son statut, son type de vente. Une vente perdue demande sa raison, choisie par la personne dans la liste de l’agence, et l’étape où elle a été perdue ; « Autre » demande une précision.', [
                'company_id' => $id,
                'stage' => ['type' => 'string', 'maxLength' => 80],
                'status' => ['type' => 'string', 'enum' => self::STATUSES],
                'sale_type' => ['type' => 'string', 'enum' => self::SALE_TYPES],
                'lost_reason' => ['type' => 'string', 'enum' => self::LOST_REASONS],
                'lost_note' => ['type' => 'string', 'maxLength' => 300, 'description' => 'La précision sur la raison : le contexte, ce que le prospect a dit.'],
                'lost_stage' => ['type' => 'string', 'maxLength' => 80],
                'note' => ['type' => 'string', 'maxLength' => 500],
            ], ['company_id']),
            $tool('log_milestone', 'Noter une date', false, 'Note une date de la vente : contact (premier contact, une seule fois), first_mail (premier mail), brief_received (brief reçu), quote_sent (devis envoyé au prospect), quote_approved (devis accepté par le prospect, pas la relecture interne), reco_sent, reco_approved (recommandation envoyée, acceptée par le prospect), follow_up (chaque relance), bu_entry (entrée dans la BU), lost.', [
                'company_id' => $id,
                'milestone' => ['type' => 'string', 'enum' => self::MILESTONES],
                'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'Aujourd’hui si absente.'],
                'note' => ['type' => 'string', 'maxLength' => 300],
            ], ['company_id', 'milestone']),
        ];
    }

    /** @return array<string,mixed> what the tool answers */
    public function call(string $workspaceId, string $name, array $arguments): array
    {
        return match ($name) {
            'search_companies' => ['matches' => $this->search($workspaceId, (string) ($arguments['query'] ?? ''))],
            'get_company' => self::view($this->company($workspaceId, $arguments)),
            'create_company' => $this->create($workspaceId, $arguments),
            'upsert_contact' => $this->contact($workspaceId, $arguments),
            'update_deal' => $this->deal($workspaceId, $arguments),
            'log_milestone' => $this->milestone($workspaceId, $arguments),
            default => throw new InvalidArgumentException('Unknown tool: ' . $name),
        };
    }

    /** @return list<array<string,mixed>> every company of the workspace, the latest first, for the page */
    public function companies(string $workspaceId): array
    {
        return array_map(self::view(...), $this->store->list(self::KIND, $workspaceId, null, 500));
    }

    /** Lower case, no accents, no legal form, letters and digits only: « SOTRA S.A. » and « Sotra » meet. */
    public static function normalized(string $name): string
    {
        $plain = strtolower((string) (\Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($name) ?? $name));
        $words = preg_split('/[^a-z0-9]+/', str_replace('.', '', $plain), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = array_values(array_diff($words, self::NOISE));

        return implode('', $kept !== [] ? $kept : $words);
    }

    /** @return list<array<string,mixed>> */
    private function search(string $workspaceId, string $query): array
    {
        $wanted = self::normalized($query);
        if ($wanted === '') {
            throw new InvalidArgumentException('Give a company name to search for.');
        }
        $found = [];
        foreach ($this->store->list(self::KIND, $workspaceId, null, 500) as $row) {
            $have = (string) $row['payload']['normalized'];
            similar_text($wanted, $have, $percent);
            $close = $have === $wanted || str_contains($have, $wanted) || str_contains($wanted, $have) || $percent >= 70;
            if ($close) {
                $found[] = ['similarity' => $have === $wanted ? 100 : (int) round($percent)] + self::view($row);
            }
        }
        usort($found, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);

        return array_slice($found, 0, 10);
    }

    /** @return array<string,mixed> */
    private function create(string $workspaceId, array $arguments): array
    {
        $name = trim((string) ($arguments['name'] ?? ''));
        $normalized = self::normalized($name);
        if ($normalized === '') {
            throw new InvalidArgumentException('The company needs a name.');
        }
        $near = $this->search($workspaceId, $name);
        $same = array_values(array_filter($near, static fn (array $match): bool => $match['similarity'] === 100));
        if ($same !== []) {
            throw new InvalidArgumentException('This company already exists (id ' . $same[0]['id'] . ', « ' . $same[0]['name'] . ' »): use it rather than creating a duplicate.');
        }
        if ($near !== [] && ($arguments['confirmed_different'] ?? false) !== true) {
            throw new InvalidArgumentException('Close companies already exist: ' . implode(', ', array_map(static fn (array $match): string => '« ' . $match['name'] . ' » (' . $match['id'] . ')', $near))
                . '. Ask the person whether it is the same company; create only if they say it is a different one, with confirmed_different.');
        }
        $row = $this->store->create(self::KIND, $workspaceId, $workspaceId, 'company:' . bin2hex(random_bytes(8)), [
            'name' => mb_substr($name, 0, 160), 'normalized' => $normalized,
            'sector' => self::text($arguments, 'sector', 120), 'size' => self::text($arguments, 'size', 60),
            'channel' => self::text($arguments, 'channel', 120), 'contacted_at' => self::date($arguments['contacted_at'] ?? null, null),
            'sale_type' => in_array($arguments['sale_type'] ?? '', self::SALE_TYPES, true) ? $arguments['sale_type'] : '',
            'contacts' => [], 'deal' => ['stage' => '', 'status' => 'open', 'lost_reason' => '', 'lost_note' => '', 'lost_stage' => ''],
            'milestones' => [], 'history' => [['at' => time(), 'text' => 'Company created.']],
        ], null, 'active');

        return self::view($row);
    }

    /** @return array<string,mixed> */
    private function contact(string $workspaceId, array $arguments): array
    {
        $row = $this->company($workspaceId, $arguments);
        $contact = [
            'first_name' => self::text($arguments, 'first_name', 80), 'last_name' => self::text($arguments, 'last_name', 80),
            'role' => self::text($arguments, 'role', 120), 'phone' => self::text($arguments, 'phone', 40),
            'email' => mb_strtolower(self::text($arguments, 'email', 160)),
        ];
        // The agency's rule for a contact, checked here and not left to the Agent.
        $missing = array_keys(array_filter(['first_name' => $contact['first_name'] === '', 'last_name' => $contact['last_name'] === '',
            'email or phone' => $contact['email'] === '' && $contact['phone'] === '']));
        if ($missing !== []) {
            throw new InvalidArgumentException('A contact needs at least: ' . implode(', ', $missing) . '. Ask the person for what is missing.');
        }
        if ($contact['email'] !== '' && filter_var($contact['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('This e-mail is not valid: ' . $contact['email'] . '.');
        }
        $contacts = $row['payload']['contacts'];
        $index = null;
        foreach ($contacts as $i => $known) {
            $sameMail = $contact['email'] !== '' && $known['email'] === $contact['email'];
            $sameName = mb_strtolower($known['first_name'] . ' ' . $known['last_name']) === mb_strtolower($contact['first_name'] . ' ' . $contact['last_name']);
            if ($sameMail || $sameName) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $contacts[] = $contact;
        } else {
            $contacts[$index] = array_merge($contacts[$index], array_filter($contact, static fn (string $value): bool => $value !== ''));
        }
        $row['payload']['contacts'] = $contacts;

        return $this->saved($row, ($index === null ? 'Contact added: ' : 'Contact updated: ') . $contact['first_name'] . ' ' . $contact['last_name'] . '.');
    }

    /** @return array<string,mixed> */
    private function deal(string $workspaceId, array $arguments): array
    {
        $row = $this->company($workspaceId, $arguments);
        $deal = $row['payload']['deal'];
        $status = $arguments['status'] ?? $deal['status'];
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('status is one of: ' . implode(', ', self::STATUSES) . '.');
        }
        $lost = $status === 'lost';
        $reason = self::text($arguments, 'lost_reason', 80);
        $lostNote = self::text($arguments, 'lost_note', 300);
        if ($lost && ($reason === '' || self::text($arguments, 'lost_stage', 80) === '')) {
            throw new InvalidArgumentException('A lost deal needs lost_reason and lost_stage.');
        }
        if ($lost && !in_array($reason, self::LOST_REASONS, true)) {
            throw new InvalidArgumentException('lost_reason is one of the agency\'s reasons: ' . implode(', ', self::LOST_REASONS) . '. Ask the person to choose one; put the details in lost_note.');
        }
        if ($lost && $reason === 'Autre' && $lostNote === '') {
            throw new InvalidArgumentException('« Autre » needs lost_note: ask the person what happened.');
        }
        $deal = [
            'stage' => array_key_exists('stage', $arguments) ? self::text($arguments, 'stage', 80) : $deal['stage'],
            'status' => $status,
            'lost_reason' => $lost ? $reason : '',
            'lost_note' => $lost ? $lostNote : '',
            'lost_stage' => $lost ? self::text($arguments, 'lost_stage', 80) : '',
        ];
        $row['payload']['deal'] = $deal;
        if (in_array($arguments['sale_type'] ?? '', self::SALE_TYPES, true)) {
            $row['payload']['sale_type'] = $arguments['sale_type'];
        }
        $note = self::text($arguments, 'note', 500);

        return $this->saved($row, 'Deal: ' . ($deal['stage'] !== '' ? $deal['stage'] . ', ' : '') . $status
            . ($status === 'lost' ? ' (' . $deal['lost_reason'] . ')' : '') . ($note !== '' ? ' — ' . $note : '') . '.');
    }

    /** @return array<string,mixed> */
    private function milestone(string $workspaceId, array $arguments): array
    {
        $row = $this->company($workspaceId, $arguments);
        $milestone = (string) ($arguments['milestone'] ?? '');
        if (!in_array($milestone, self::MILESTONES, true)) {
            throw new InvalidArgumentException('milestone is one of: ' . implode(', ', self::MILESTONES) . '.');
        }
        $date = self::date($arguments['date'] ?? null, date('Y-m-d'));
        $note = self::text($arguments, 'note', 300);
        if ($milestone === 'contact') {
            // The first contact is the company's own date (14/11: it showed twice, once from the record, once here).
            $row['payload']['contacted_at'] = $date;

            return $this->saved($row, 'Milestone contact on ' . $date . '.');
        }
        // The same date noted again keeps one line: an Agent that resumes may repeat itself.
        $milestones = array_values(array_filter($row['payload']['milestones'], static fn (array $known): bool
            => !($known['milestone'] === $milestone && $known['date'] === $date)));
        $milestones[] = ['milestone' => $milestone, 'date' => $date, 'note' => $note];
        $row['payload']['milestones'] = $milestones;

        return $this->saved($row, 'Milestone ' . $milestone . ' on ' . $date . '.');
    }

    private function company(string $workspaceId, array $arguments): array
    {
        $id = (string) ($arguments['company_id'] ?? '');
        try {
            $row = $this->store->get($id, $workspaceId);
        } catch (\Throwable) {
            $row = null;
        }
        if (!is_array($row) || $row['kind'] !== self::KIND) {
            throw new InvalidArgumentException('No company with the id « ' . $id . ' »: find it with search_companies.');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function saved(array $row, string $line): array
    {
        $row['payload']['history'] = array_slice([...$row['payload']['history'], ['at' => time(), 'text' => $line]], -100);

        return self::view($this->store->save($row));
    }

    /** @return array<string,mixed> */
    private static function view(array $row): array
    {
        $payload = $row['payload'];

        return [
            'id' => $row['id'], 'name' => $payload['name'], 'sector' => $payload['sector'], 'size' => $payload['size'],
            'channel' => $payload['channel'], 'contacted_at' => $payload['contacted_at'], 'sale_type' => $payload['sale_type'],
            'contacts' => $payload['contacts'], 'deal' => $payload['deal'], 'milestones' => $payload['milestones'],
            'history' => array_slice($payload['history'], -20), 'updated_at' => $row['updated_at'],
        ];
    }

    private static function text(array $arguments, string $key, int $max): string
    {
        return mb_substr(trim((string) ($arguments[$key] ?? '')), 0, $max);
    }

    private static function date(mixed $value, ?string $otherwise): ?string
    {
        if (!is_string($value) || $value === '') {
            return $otherwise;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Dates are written YYYY-MM-DD: ' . $value . '.');
        }

        return $value;
    }
}
