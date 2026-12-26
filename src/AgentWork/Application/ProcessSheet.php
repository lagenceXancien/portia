<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A process made by talking (lot 1 of « Workflows Portia : une seule expérience », 15/11, Yves: « que l'utilisateur
 * crée son workflow une seule fois sans passer par 3 modules »). The chat writes one sheet: the process as tagged
 * text, the Agents its steps need that do not exist yet, and the method they follow. « Make » creates them all at
 * once: the Agents, the savoir-faire, then the process itself, drawn by the same reader as the Processes page.
 */
final class ProcessSheet
{
    /** What a new Agent may spend on one run of a step, until its owner changes it on its sheet. */
    public const RUN_CREDITS = 1000;
    private const MAX_AGENTS = 5;
    private const HIDDEN = ['start', 'end', 'process', 'phase'];
    /** A sheet already made, by its text: made again, or opened again after a reload, it gives the same process. */
    private const MADE = 'process_sheet_made';
    private const OFFERED = 'automate_offer';
    /** How a process is written as tagged text: the blocks and their settings, read back by ProcessTags. */
    private const TAGS = <<<'GUIDE'
        A process is text made of tags in square brackets; the blocks run in the order written.
        Tag names and settings are read in French or English; keep the language of the quoted text.

        Head, once, first:
        [Processus : Name ; description : one sentence ; lancé par : @Position ; au lancement, demander : Question, Other question oui/non, Size (A / B / C), Delivery date (date) ; délais : jours ouvrés]
        Every setting of the head but the name is optional.

        A block: [Type #ref : label ; setting : value ; setting : value]
        « #ref » is optional: a short name without spaces, needed only when an arrow points to the block.
        After a block comes the next one written, unless it ends with « → #ref ».
        People are written @Position, @First Last, or @lanceur (whoever launches). {Question} in a label,
        a message or an instruction is replaced by the answer given.

        Types and their own settings:
        - Tâche: a person does something. qui ; délai : 3 jours (or « 5 jours ouvrés ») ; message : « … »
          When qui is a @Position with several holders, everyone gets it by default; add « attribution : un seul » to assign only one holder.
          The message is read by that person: written to them (« Relisez le devis »),
          never about them (« Le chef de projet relit »).
        - Agent: an AI Agent works alone on the folder. agent : exact name ; consigne : what to do
          qui : @Position / @Role (optional: the person responsible for this step; receives the Agent's work, questions and approval requests)
          rend : what it hands to the blocks after it, written like the questions of the head
          (rend : Statut (Gagné / Perdu), Montant). Later blocks read them as {Statut}, and « Si » decides on them.
        - Validation: a person approves or refuses. qui ; si oui → #ref ; si non → #ref
          Several people: qui : @A, @B ; type : en chaîne | tous | premier
        - Choix: a person picks an answer. qui ; si « Answer » → #ref (two answers at least)
        - Si: Portia decides alone. [Si : {Question} = value ; si oui → #ref ; si non → #ref]
        - Désigner: a person names who does what follows. qui ; parmi : @A, @B ; devient : @Role
        - Répartir: a person hands out tasks on the way. qui ; parmi : @A, @B
        - Demander: a person answers questions on the way. qui ; questions : written like those of the head
        - Réponse attendue: waits for an answer from someone named (de : le client, l'assureur, un fournisseur…).
          de ; délai ; relance : 3 jours, 7 jours, puis 14 jours ;
          si pas de réponse : oui | non | refus | attendre ; si oui → #ref ; si non → #ref ; si refus → #ref
        - Réunion: a person holds a meeting; goes on once its transcript is in the folder. qui ; délai
        - Document: a person puts a document in the folder. qui ; délai ; relance : tous les 3 jours
        - Dossier: acts on the folder. nom : {Question} and/or sous-dossiers : A, B and/or ranger dans : Team name (one is required).
          « nom » opens a folder of that name in the project, one per launch (a client, a prospect): the subfolders
          are made in it, and every block after it works there.
        - Action: one action of an application connected by whoever launches, done directly, without an Agent:
          cheaper, quicker, always the same. outil : Application / ACTION_NAME ;
          avec : field = « value » | other_field = « Devis {Question} » (the action's own field names) ;
          accord : oui (whoever launches approves it first; leave it out otherwise) ;
          rend : Name = field (fields of the application's answer, read by later blocks as {Name}).
          A file field takes a document of the folder as { "portia_document_id": "…" }.
          Prefer it to an Agent when the step is one known action with known fields; an Agent when it needs judgement.
        - Prévenir: tells a person. qui ; message : « … »
        - Attendre: pendant : 3 jours
        - Jalon: a marker, nothing to do.
        - Fin: the process ends. Write it once, as [Fin #fin].
        Any working block may add: facultatif : oui ; à la demande : oui ;
          si échec → #ref (the way taken when it cannot go on: an Agent that fails, a task deleted, nobody to take it).

        Phases group blocks; the blocks sit inside the phase's brackets, one per line:
        [Phase : Name ; délai : 21 jours
          [Tâche : … ; qui : @Position]
        ]
        GUIDE;

    public function __construct(
        private AgentDefinitions $agents,
        private SavoirFaire $savoirFaire,
        private ProcessDrafts $drafts,
        private ProcessTemplates $templates,
        private ?MissionStore $store = null,
    ) {
    }

    /** @param list<string> $agents the names of the Agents that already work alone here */
    /** @param list<string> $apps the applications whoever writes it connected, for the Action blocks */
    public static function guide(array $agents, array $apps = []): string
    {
        $names = $agents === [] ? '- none yet' : implode("\n", array_map(static fn (string $name): string => '- ' . $name, $agents));
        $connected = $apps === [] ? '- none yet' : implode("
", array_map(static fn (string $name): string => '- ' . $name, $apps));

        return <<<GUIDE
How to write the sheet, then call process_sheet again with the whole of it each time it changes:
- text: the process as tagged text, written as below. Head first: name, one-sentence description, and
  « démarre : quand un projet est créé » (or a document, a meeting, a date, or « par adresse d'appel, sur
  <folder> » when a form or another tool starts it) when it starts by itself;
  leave « démarre » out when someone launches it. Then one block per step, in order. A person approves:
  [Validation …]. Someone outside must answer (a client, an insurer…): [Réponse attendue … ; de : …] with its delay and reminders. An AI does a step:
  [Agent : … ; agent : exact name ; consigne : what to do]. Waiting a delay: [Attendre : pendant : 7 jours].
  A mail to send: the Agent step prepares it (its consigne says « prépare le mail » with whom it goes to), and the
  [Validation] right after it shows the mail to the person, who corrects and sends it. Never add a step that sends.
- new_agents: one entry for each Agent named in a block that is not in the list below: name (exactly as in
  the block), role (one or two words), instructions (its whole job as numbered steps, 100 to 400 words, in the
  person's language), run_budget (the most one run may spend, in credits, when the person gave an amount).
  Reuse an Agent of the list whenever one fits.
- savoir_faire: only when the person gave a method or procedure: name, when (one sentence), steps.
- process_id: only to change a process that exists, quoted in the conversation with its id: text is then that
  whole process with the change asked, nothing else changed; leave it out for a new process.
Ask what you cannot guess and that changes the process (who approves, how long to wait) with ask_questions,
at most two rounds. Never say it is made: the person makes it from the card.

Agents that already work alone here:
{$names}

Applications connected, for Action blocks (a wrong action or field name comes back with the right ones):
{$connected}

GUIDE . self::TAGS;
    }

    /**
     * The sheet kept to what can be made, with what the pane shows: the start, the steps in order, who does each.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) the sheets are pure helpers, without state
     * @param list<string> $agents the names of the Agents that already work alone here
     * @return array<string,mixed>
     */
    public static function sheet(array $data, array $agents = []): array
    {
        $text = mb_substr(trim((string) ($data['text'] ?? '')), 0, 8000);
        $known = array_map(ProcessTags::plain(...), $agents);
        $new = [];
        foreach (is_array($data['new_agents'] ?? null) ? $data['new_agents'] : [] as $agent) {
            $name = mb_substr(trim((string) ($agent['name'] ?? '')), 0, 120);
            $instructions = mb_substr(trim((string) ($agent['instructions'] ?? '')), 0, 20000);
            if ($name === '' || $instructions === '' || in_array(ProcessTags::plain($name), $known, true)) {
                continue;
            }
            $known[] = ProcessTags::plain($name);
            $new[] = ['name' => $name, 'role' => mb_substr(trim((string) ($agent['role'] ?? '')), 0, 40),
                'instructions' => $instructions,
                'run_budget' => AgentSheet::budget($agent['run_budget'] ?? null) ?? (float) self::RUN_CREDITS];
        }
        $method = is_array($data['savoir_faire'] ?? null) ? SavoirFaire::sheet($data['savoir_faire'] + ['shared' => true]) : null;
        $read = ProcessTags::read($text);
        $steps = [];
        foreach ($read['segments'] as $segment) {
            $step = $segment['step'] ?? null;
            if (!is_array($step) || in_array($step['type'] ?? '', self::HIDDEN, true)) {
                continue;
            }
            $who = ltrim((string) ($step['agent'] ?? '') !== '' ? (string) $step['agent'] : (string) ($step['who'] ?? ''), '@');
            $steps[] = [
                'type' => (string) ($step['type'] ?? ''), 'kind' => self::kind((string) ($step['type'] ?? '')),
                'label' => (string) ($step['label'] ?? ''),
                // « @lanceur » as people say it, not as the tag writes it.
                'who' => in_array(ProcessTags::plain($who), ['lanceur', 'launcher', 'celui qui lance', 'whoever launches'], true) ? __('Whoever launches it') : $who,
            ] + (($step['type'] ?? '') === 'action' ? [
                'tool' => (array) ($step['tool'] ?? []), 'with' => (array) ($step['with'] ?? []), 'approve' => !empty($step['approve']),
                // The tag as written, so that the pane's menus rewrite it in the text.
                'tag' => (string) ($step['tag'] ?? ''),
            ] : []);
        }

        return [
            'name' => $read['name'], 'description' => $read['description'], 'starts' => self::starts($read['starts']),
            'steps' => $steps, 'new_agents' => array_slice($new, 0, self::MAX_AGENTS),
            'savoir_faire' => $method !== null && $method['name'] !== '' && $method['steps'] !== '' ? $method : null,
            'notes' => array_values(array_map(static fn (array $note): string => (string) $note['text'],
                array_filter($read['notes'], static fn (array $note): bool => ($note['level'] ?? '') !== 'ok'))),
            'text' => $text,
            // Changing a process that exists (lot 5, 16/11): « Save » publishes it again, under the same id.
            'process_id' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) ($data['process_id'] ?? '')) === 1
                ? (string) $data['process_id'] : null,
        ];
    }

    /** @return list<string> the names of the Agents that may run a step alone, as the Processes page offers them */
    public function workingAlone(WorkspaceEntity $workspace, UserEntity $user): array
    {
        return array_column($this->alone($workspace, $user), 'name');
    }

    /**
     * Makes everything the sheet says, in order: the missing Agents, the method, then the process (published).
     *
     * @return array{process: array{id:string,name:string}, agents: list<array{id:string,name:string}>, savoir_faire: ?array{id:string,name:string}}
     */
    public function create(UserEntity $user, WorkspaceEntity $workspace, array $data, string $key): array
    {
        $sheet = self::sheet($data, $this->workingAlone($workspace, $user));
        if ($sheet['name'] === '' || $sheet['steps'] === []) {
            throw new \InvalidArgumentException('process_sheet_incomplete');
        }
        $already = $this->made($workspace, $data);
        if ($already !== null) {
            return $already;
        }
        $made = [];
        if ($sheet['new_agents'] !== []) {
            $model = (string) ($this->agents->scratchModels($workspace)[0]['id'] ?? '');
            foreach ($sheet['new_agents'] as $index => $agent) {
                $saved = $this->agents->saveForWorkspace($user, $workspace, [
                    'name' => $agent['name'], 'role' => $agent['role'], 'usage' => '', 'instructions' => $agent['instructions'],
                    'model' => $model, 'status' => true,
                    'automation' => ['enabled' => true, 'max_credits' => $agent['run_budget']],
                ], $key . ':agent:' . $index);
                $made[] = ['id' => (string) $saved['id'], 'name' => $agent['name']];
            }
        }
        $method = null;
        if ($sheet['savoir_faire'] !== null) {
            $document = $this->savoirFaire->create($user, $workspace, $sheet['savoir_faire']);
            $method = ['id' => (string) $document->getId(), 'name' => (string) $document->getTitle()->value];
        }
        $drawing = $this->drafts->draw($workspace, $sheet['text'], $this->alone($workspace, $user), $user->getLanguage()->value);
        $process = $this->templates->save((string) $workspace->getId(), (string) $user->getId(),
            $drawing + ($sheet['process_id'] !== null ? ['id' => $sheet['process_id']] : []));

        $result = ['process' => ['id' => (string) $process['id'], 'name' => (string) $process['name']], 'agents' => $made, 'savoir_faire' => $method];
        if ($this->store !== null) {
            $row = $this->store->create(self::MADE, (string) $workspace->getId(), (string) $user->getId(), self::key($data), $result, null, 'done');
            if ($row['payload'] !== $result) {
                $row['payload'] = $result;
                $this->store->save($row);
            }
        }

        return $result;
    }

    /**
     * « Automatique la prochaine fois » (lot 6, 16/11): the latest work an Agent finished for this person from the
     * Chat or by hand, within two days, that changed at least two things; offered once, until answered.
     *
     * @return array{mission_id:string,agent:string,did:list<string>,prompt:string}|null
     */
    public function offer(WorkspaceEntity $workspace, UserEntity $user): ?array
    {
        if ($this->store === null) {
            return null;
        }
        $ws = (string) $workspace->getId();
        foreach ($this->store->list('mission', $ws, null, 30) as $mission) {
            $payload = $mission['payload'];
            if ($mission['owner_id'] !== (string) $user->getId() || $mission['status'] !== 'succeeded'
                || !in_array($payload['created_by_trigger'] ?? 'manual', ['chat', 'manual'], true)
                || ($payload['configuration']['dry_run'] ?? false) === true
                || (int) $mission['updated_at'] < time() - 2 * 86400) {
                continue;
            }
            if ($this->store->byKey(self::OFFERED, $ws, 'mission:' . $mission['id']) !== null) {
                return null;
            }
            $did = self::changes($this->store->all('operation', $ws, (string) $mission['id']));
            if (count($did) < 2) {
                continue;
            }

            return ['mission_id' => (string) $mission['id'], 'agent' => (string) ($payload['configuration']['agent_label'] ?? ''),
                'did' => array_slice($did, 0, 5), 'prompt' => mb_substr((string) ($payload['prompt'] ?? ''), 0, 1500)];
        }

        return null;
    }

    /** The offer answered (yes or not now): it is not made again for that work. */
    public function answered(WorkspaceEntity $workspace, UserEntity $user, string $missionId): void
    {
        $this->store?->create(self::OFFERED, (string) $workspace->getId(), (string) $user->getId(), 'mission:' . $missionId, [], null, 'done');
    }

    /**
     * What a work changed, in words: its operations done for real that change something.
     *
     * @param iterable<array<string,mixed>> $operations
     * @return list<string>
     */
    public static function changes(iterable $operations): array
    {
        $did = [];
        // In the order they were done.
        $operations = is_array($operations) ? $operations : iterator_to_array($operations, false);
        usort($operations, static fn (array $a, array $b): int => (int) ($a['created_at'] ?? 0) <=> (int) ($b['created_at'] ?? 0));
        foreach ($operations as $operation) {
            $payload = $operation['payload'];
            if ($operation['status'] !== 'done' || ($payload['read_only'] ?? true) !== false || ($payload['simulated'] ?? false) === true) {
                continue;
            }
            $did[] = (string) ($payload['context']['what'] ?? MissionTools::operationLabel($operation));
        }

        return array_values(array_unique(array_filter($did)));
    }

    /** @return array<string,mixed>|null what this sheet made, while its process is still there */
    public function made(WorkspaceEntity $workspace, array $data): ?array
    {
        $row = $this->store?->byKey(self::MADE, (string) $workspace->getId(), self::key($data));
        if ($row === null) {
            return null;
        }
        try {
            $this->templates->get((string) $row['payload']['process']['id'], (string) $workspace->getId());
        } catch (\Throwable) {
            return null;
        }

        return $row['payload'];
    }

    private static function key(array $data): string
    {
        return 'sheet:' . (is_string($data['text'] ?? null) ? $data['text'] : json_encode($data));
    }

    /** @return list<array{id:string,name:string}> */
    private function alone(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $agents = array_filter($this->agents->availableFor($workspace, $user),
            static fn (array $agent): bool => ($agent['automation']['enabled'] ?? false) === true);

        return array_values(array_map(static fn (array $agent): array => ['id' => (string) $agent['id'], 'name' => (string) $agent['name']], $agents));
    }

    /** How the process starts, in the person's words. */
    private static function starts(?array $starts): string
    {
        return match ($starts['event'] ?? null) {
            null => __('Launched by hand'),
            'folder.created' => match ($starts['folder_type'] ?? '') {
                'top' => __('When a project is created'),
                default => __('When a folder is created'),
            },
            'folder.document_added' => __('When a document arrives in a folder'),
            'meeting.transcribed' => __('When a meeting is transcribed'),
            'schedule' => __('On a date'),
            'call' => __('At its call address'),
            default => __('Launched by hand'),
        };
    }

    /** What kind of step, in the person's words. */
    public static function kind(string $type): string
    {
        return match ($type) {
            'agent' => __('Agent'),
            'action' => __('Action'),
            'approval' => __('Approval'),
            'client' => __('Awaited answer'),
            'wait' => __('Wait'),
            'task' => __('Task'),
            'notify' => __('Notice'),
            'choice', 'if' => __('Choice'),
            default => '',
        };
    }
}
