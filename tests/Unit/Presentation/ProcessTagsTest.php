<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use Presentation\Validation\ValidationException;
use ReflectionClass;

/** 05/11, lot 1: a process written with tags is drawn exactly as written, without the AI. */
final class ProcessTagsTest extends TestCase
{
    private const POSITIONS = [['id' => 'pos-bum', 'name' => 'BUM'], ['id' => 'pos-sp', 'name' => 'Strategic Planner']];
    private const AGENTS = [['id' => 'agent-brief', 'name' => 'Lecteur de brief'], ['id' => 'agent-2', 'name' => 'Autre']];
    private const PEOPLE = [['id' => 'user-awa', 'name' => 'Awa Koné']];

    public function testTheEightBlocksOfTodayAreReadAsWritten(): void
    {
        $text = <<<'TEXT'
            [Processus : Prospect ; description : Du repérage à la recommandation]
            [Tâche : Créer le dossier ; qui : @lanceur ; délai : 1 jour]
            [Agent #brief : Lire le brief ; agent : @lecteur de brief ; consigne : « Liste ce qui manque ; sois bref. » ; plafond : 500]
            [Validation : La Big Idea ; qui : @BUM ; si oui → #reco ; si non → #brief]
            [Tâche #reco : Écrire la recommandation ; qui : @Strategic Planner ; délai : 3 semaines]
            [Prévenir : C'est prêt ; qui : @Awa Koné ; message : « La reco est prête. »]
            [Attendre : 2 jours]
            [Attendre : une réunion transcrite]
            [Avis du client : L'offre ; si oui → #fin ; si non → #reco]
            [Fin #fin]
            TEXT;

        $drawing = $this->drawn($text);
        $nodes = array_column($drawing['nodes'], null, 'label');

        self::assertSame('Prospect', $drawing['name']);
        self::assertSame('Du repérage à la recommandation', $drawing['description']);
        self::assertSame(['type' => 'launcher', 'id' => null], $nodes['Créer le dossier']['config']['who']);
        self::assertSame(1, $nodes['Créer le dossier']['config']['due_days']);
        self::assertSame(['agent_id' => 'agent-brief', 'prompt' => 'Liste ce qui manque ; sois bref.', 'credit_cap' => 500.0], $nodes['Lire le brief']['config']);
        self::assertSame(['type' => 'position', 'id' => 'pos-bum'], $nodes['La Big Idea']['config']['who']);
        self::assertSame(21, $nodes['Écrire la recommandation']['config']['due_days']);
        self::assertSame(['type' => 'user', 'id' => 'user-awa'], $nodes["C'est prêt"]['config']['who']);
        self::assertSame('La reco est prête.', $nodes["C'est prêt"]['config']['message']);
        self::assertSame(['days' => 2, 'hours' => 0], $nodes['2 jours']['config']);
        self::assertSame(['event' => 'meeting.transcribed'], $nodes['une réunion transcrite']['config']);

        $arrows = self::arrows($drawing);
        self::assertContains('La Big Idea>Écrire la recommandation:yes', $arrows);
        self::assertContains('La Big Idea>Lire le brief:no', $arrows);
        self::assertContains("L'offre>Écrire la recommandation:no", $arrows);
        self::assertSame([], array_filter($drawing['notes'], static fn (array $note): bool => $note['level'] !== 'ok'));
        self::assertCount(10, ProcessTemplates::checked($drawing)['nodes']);
    }

    /** 07/11, lot 3: the head says who may launch the process and which one starts at its end. */
    public function testTheHeadSaysWhoLaunchesAndWhatFollows(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : Prospect ; lancé par : @BUM, @Awa Koné, @Stagiaire ; suite : « Devis »]
            [Tâche : Qualifier le prospect]
            TEXT);

        self::assertSame([['type' => 'position', 'id' => 'pos-bum'], ['type' => 'user', 'id' => 'user-awa']], $drawing['launched_by']);
        self::assertSame('process-quote', $drawing['then']);
        self::assertCount(1, array_filter($drawing['notes'], static fn (array $note): bool => str_contains($note['text'], 'Stagiaire')));
        $kept = ProcessTemplates::checked($drawing);
        self::assertSame('process-quote', $kept['then']);
        self::assertCount(2, $kept['launched_by']);

        $unknown = $this->drawn('[Processus : Prospect ; suite : Facture]' . "
" . '[Tâche : Qualifier]');
        self::assertSame('', $unknown['then']);
    }

    /** 07/11: several people on a task, a choice or a designation: a task for each, never red. */
    public function testSeveralPeopleOnATaskOrAChoiceGetATaskEach(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : Brief]
            [Tâche : Lire le brief ; qui : @BUM, @Awa Koné]
            [Choix : Quelle BU ? ; qui : @BUM, @Strategic Planner ; si « Corporate » → #fin ; si « Retail » → #fin]
            [Fin #fin]
            TEXT);
        $nodes = array_column($drawing['nodes'], null, 'label');

        self::assertSame('task', $nodes['Lire le brief']['type']);
        self::assertSame([['type' => 'user', 'id' => 'user-awa']], $nodes['Lire le brief']['config']['others']);
        self::assertSame('choice', $nodes['Quelle BU ?']['type']);
        self::assertSame([['type' => 'position', 'id' => 'pos-sp']], $nodes['Quelle BU ?']['config']['others']);
        self::assertFalse(ProcessTemplates::hasTodo(ProcessTemplates::checked($drawing)));
    }

    /** 11/11: a name that holds « et » or « and » stays one name; the word parts names only before an « @ ». */
    public function testANameMayHoldAnd(): void
    {
        $read = ProcessTags::read(
            '[Tâche : Lire ; qui : @Head of Growth and Strategy et @Recherche et Développement, @BUM and @Awa Koné]',
        );
        $step = $read['segments'][0]['step'];

        self::assertSame('Head of Growth and Strategy', $step['who']);
        self::assertSame(['Recherche et Développement', 'BUM', 'Awa Koné'], $step['others']);
    }

    /** 11/11: deadlines in working days, said in the head or in any deadline; week-ends are skipped. */
    public function testDeadlinesCountWorkingDays(): void
    {
        $head = ProcessTags::read('[Processus : Devis ; délais : jours ouvrés]' . "
" . '[Tâche : Chiffrer ; délai : 3 jours]');
        self::assertTrue($head['working_days']);
        self::assertSame(3, $head['segments'][0]['step']['due_days']);

        $block = ProcessTags::read('[Processus : Devis]' . "
" . '[Tâche : Chiffrer ; délai : 1 semaine ouvrée]');
        self::assertTrue($block['working_days']);
        self::assertSame(5, $block['segments'][0]['step']['due_days']);
        self::assertFalse(ProcessTags::read('[Tâche : Chiffrer ; délai : 1 semaine]')['working_days']);
        self::assertSame([7, 0], ProcessTags::duration('1 semaine'));
        self::assertSame([2, 0], ProcessTags::duration('2 working days'));

        // Friday 13 November 2026, 10:00: one working day later is Monday, three are Wednesday.
        $friday = (new \DateTime('2026-11-13 10:00:00'))->getTimestamp();
        self::assertSame('2026-11-16 10:00', date('Y-m-d H:i', ProcessSteps::dueAt($friday, 1, true)));
        self::assertSame('2026-11-18 10:00', date('Y-m-d H:i', ProcessSteps::dueAt($friday, 3, true)));
        self::assertSame('2026-11-14 10:00', date('Y-m-d H:i', ProcessSteps::dueAt($friday, 1)));
        self::assertTrue($this->drawn('[Processus : Devis ; délais : jours ouvrés]' . "
" . '[Tâche : Chiffrer]' . "
" . '[Fin]')['working_days']);
    }

    /** Verrou 6 (08/12): « si échec → #x » is the way any block takes when it cannot go on. */
    public function testAFailureWayIsRead(): void
    {
        $text = '[Processus : Devis]' . PHP_EOL
            . '[Tâche : Chiffrer ; qui : @BUM ; si échec → #secours ; → #fin]' . PHP_EOL
            . '[Tâche #secours : Chiffrer à la main ; qui : @BUM]' . PHP_EOL
            . '[Fin #fin]';
        $drawing = ProcessTemplates::checked($this->drawn($text));
        $nodes = array_column($drawing['nodes'], null, 'label');
        $ways = [];
        foreach ($drawing['edges'] as $edge) {
            if ($edge['from'] === $nodes['Chiffrer']['id']) {
                $ways[$edge['port']] = $edge['to'];
            }
        }

        self::assertSame($nodes['Chiffrer à la main']['id'], $ways['failed']);
        self::assertSame('next', array_search($nodes['Fin']['id'] ?? $drawing['nodes'][array_key_last($drawing['nodes'])]['id'], $ways, true));
    }

    /** 11/11: the client may refuse, a third way; reminders may follow a rhythm, then stop. */
    public function testTheClientRefusalAndARhythmOfRemindersAreRead(): void
    {
        $text = '[Processus : Devis]' . PHP_EOL
            . '[Avis du client #avis : Réponse au devis ; relance : 3 jours, 7 jours, puis 14 jours → @BUM ; délai : 30 jours'
            . ' ; si pas de réponse : refus ; si oui → #gagne ; si non → #revoir ; si refus → #perdu]' . PHP_EOL
            . '[Tâche #gagne : Lancer ; qui : @BUM ; → #fin]' . PHP_EOL
            . '[Tâche #revoir : Revoir le devis ; qui : @BUM ; → #avis]' . PHP_EOL
            . '[Tâche #perdu : Archiver ; qui : @BUM]' . PHP_EOL
            . '[Fin #fin]';
        $drawing = $this->drawn($text);
        $nodes = array_column($drawing['nodes'], null, 'label');
        $client = $nodes['Réponse au devis'];

        self::assertSame([3, 7, 14], $client['config']['remind_plan']);
        self::assertArrayNotHasKey('remind_days', $client['config']);
        self::assertSame('refused', $client['config']['silent']);
        $ways = [];
        foreach ($drawing['edges'] as $edge) {
            if ($edge['from'] === $client['id']) {
                $ways[$edge['port']] = $edge['to'];
            }
        }
        self::assertSame($nodes['Archiver']['id'], $ways['refused']);
        self::assertSame($nodes['Lancer']['id'], $ways['yes']);
        self::assertFalse(ProcessTemplates::hasTodo(ProcessTemplates::checked($drawing)));
        self::assertSame([], ProcessTags::rhythm('tous les 3 jours'));
        self::assertSame([2, 5], ProcessTags::rhythm('après 2 jours, puis 1 semaine ouvrée'));
    }

    /** 11/11: a question answered from a list of choices, written between brackets. */
    public function testAQuestionMayOfferAListOfChoices(): void
    {
        $read = ProcessTags::read(
            '[Processus : Prospect ; au lancement, demander : Nom, Taille (Start up / PME / Multinationale), Brief (oui/non)]',
        );

        self::assertSame([
            ['label' => 'Nom', 'type' => 'text'],
            ['label' => 'Taille', 'type' => 'choice', 'options' => ['Start up', 'PME', 'Multinationale']],
            ['label' => 'Brief', 'type' => 'yesno'],
        ], $read['ask']);
        self::assertSame(
            [['label' => 'Taille', 'type' => 'choice', 'options' => ['PME', 'Start up']], ['label' => 'Seul', 'type' => 'text']],
            ProcessTemplates::questions([
                ['label' => 'Taille', 'type' => 'choice', 'options' => ['PME', ' pme ', 'Start up', '']],
                ['label' => 'Seul', 'type' => 'choice', 'options' => ['Un']],
            ]),
        );
    }

    /** 11/11: a task may carry the message to send, its {questions} answered when the task is given. */
    public function testATaskCarriesTheMessageToSend(): void
    {
        $drawing = $this->drawn(
            '[Processus : Brief ; au lancement, demander : Prospect]' . PHP_EOL
            . '[Tâche : Envoyer le mail ; qui : @BUM ; message : « Bonjour {Prospect}, voici notre template ; à compléter. »]'
            . PHP_EOL . '[Fin]',
        );
        $task = array_column(ProcessTemplates::checked($drawing)['nodes'], null, 'label')['Envoyer le mail'];

        self::assertSame('Bonjour {Prospect}, voici notre template ; à compléter.', $task['config']['message']);
        $filled = ProcessSteps::filled($task, [['label' => 'Prospect', 'type' => 'text', 'value' => 'Orange']]);
        self::assertSame('Bonjour Orange, voici notre template ; à compléter.', $filled['config']['message']);
    }

    /** 11/11: the team a folder goes in may be an answer, chosen while the process runs. */
    public function testTheTeamOfAFolderMayBeAnAnswer(): void
    {
        $drawing = $this->drawn(
            '[Processus : Passation ; au lancement, demander : Équipe (BU Essai / BU ENOSIS)]' . PHP_EOL
            . '[Dossier : Ranger le client ; ranger dans : {Équipe}]' . PHP_EOL . '[Fin]',
        );
        $folder = array_column(ProcessTemplates::checked($drawing)['nodes'], null, 'label')['Ranger le client'];

        self::assertSame('{Équipe}', $folder['config']['team']);
        $filled = ProcessSteps::filled($folder, [['label' => 'Équipe', 'type' => 'choice', 'value' => 'BU Essai']]);
        self::assertSame('BU Essai', $filled['config']['team']);
    }

    /**
     * 08/12, seen on the recette: the Chat named the question « Brief (document) » and the Agent's instruction said
     * {Brief}, so the brief never reached it; an arrow after the message was read as part of it; the folder of the
     * prospect could not be named.
     */
    public function testWhatTheChatWroteForANewProspectIsReadAsMeant(): void
    {
        $drawing = $this->drawn(
            '[Processus : Prospect ; au lancement, demander : Nom du prospect, Brief (document)]' . PHP_EOL
            . '[Dossier : {Nom du prospect} ; nom : {Nom du prospect} ; sous-dossiers : Brief, Devis]' . PHP_EOL
            . '[Agent : Lire le brief ; agent : @Lecteur de brief ; consigne : « Lis le brief ({Brief}). » ; rend : Besoin (devis / recommandation)]' . PHP_EOL
            . '[Si : {Besoin} = devis ; si oui → #devis ; si non → #reco]' . PHP_EOL
            . '[Tâche #reco : Préparer la reco ; qui : @BUM ; message : « Pour {Nom du prospect}. » → #fin]' . PHP_EOL
            . '[Tâche #devis : Chiffrer ; qui : @BUM]' . PHP_EOL . '[Fin #fin]',
        );
        $nodes = array_column(ProcessTemplates::checked($drawing)['nodes'], null, 'label');
        $answers = [
            ['label' => 'Nom du prospect', 'type' => 'text', 'value' => 'Dupain'],
            ['label' => 'Brief (document)', 'type' => 'text', 'value' => 'Brief-Dupain.docx'],
            ['label' => 'Besoin', 'type' => 'choice', 'value' => 'devis'],
        ];

        self::assertSame('Lis le brief (Brief-Dupain.docx).', ProcessSteps::filled($nodes['Lire le brief'], $answers)['config']['prompt']);
        self::assertSame('Dupain', ProcessSteps::filled($nodes['{Nom du prospect}'], $answers)['config']['name']);
        self::assertSame(['Brief', 'Devis'], $nodes['{Nom du prospect}']['config']['subfolders']);
        self::assertSame('Pour {Nom du prospect}.', $nodes['Préparer la reco']['config']['message']);
        // The arrow after the message ends the block: the task goes to the end, not on to « Chiffrer ».
        self::assertContains('Préparer la reco>:next', self::arrows($drawing));
        self::assertSame('yes', ProcessSteps::decided(['question' => 'Besoin (devis / recommandation)', 'op' => '=', 'value' => 'devis'], $answers));
    }

    /** 11/11: « Répartir » is read with whom tasks may be handed to. */
    public function testShareOutIsRead(): void
    {
        $drawing = $this->drawn(
            '[Processus : Reco]' . PHP_EOL
            . '[Répartir : Attribuer les tâches ; qui : @BUM ; parmi : @Strategic Planner, @Awa Koné ; délai : 2 jours]'
            . PHP_EOL . '[Fin]',
        );
        $share = array_column(ProcessTemplates::checked($drawing)['nodes'], null, 'label')['Attribuer les tâches'];

        self::assertSame('share', $share['type']);
        self::assertSame(['type' => 'position', 'id' => 'pos-bum'], $share['config']['who']);
        self::assertSame(
            [['type' => 'position', 'id' => 'pos-sp'], ['type' => 'user', 'id' => 'user-awa']],
            $share['config']['among'],
        );
        self::assertSame(2, $share['config']['due_days']);
        self::assertFalse(ProcessTemplates::hasTodo(ProcessTemplates::checked($drawing)));
    }

    /** 11/11: a question answered with a date, picked on a calendar and read day first. */
    public function testAQuestionMayAskADate(): void
    {
        $read = ProcessTags::read('[Processus : Reco ; au lancement, demander : Prospect, Date de livraison (date)]');

        self::assertSame(
            [['label' => 'Prospect', 'type' => 'text'], ['label' => 'Date de livraison', 'type' => 'date']],
            $read['ask'],
        );
        self::assertSame($read['ask'], ProcessTemplates::questions($read['ask']));
        $node = ['id' => 't', 'type' => 'task', 'label' => 'Livrer le {Date de livraison}', 'config' => []];
        $answers = [['label' => 'Date de livraison', 'type' => 'date', 'value' => '2026-11-30']];
        self::assertSame('Livrer le 30/11/2026', ProcessSteps::filled($node, $answers)['label']);
    }

    /** 07/11: « au lancement, demander » is the form filled at launch; « oui/non » asks yes or no. */
    public function testTheFormAtLaunchIsReadFromTheHead(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : Prospect ; au lancement, demander : nom du prospect, secteur, digital oui/non]
            [Tâche : Appeler {nom du prospect}]
            TEXT);

        self::assertSame([
            ['label' => 'nom du prospect', 'type' => 'text'], ['label' => 'secteur', 'type' => 'text'],
            ['label' => 'digital', 'type' => 'yesno'],
        ], ProcessTemplates::checked($drawing)['ask']);
        self::assertSame('Appeler {nom du prospect}', array_column($drawing['nodes'], 'label')[1]);
    }

    /** 07/11: « Si » decides alone from the form; an answer without its arrow goes on to the next block. */
    public function testIfIsReadWithItsConditionAndArrows(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : Prospect ; au lancement, demander : digital oui/non, budget]
            [Si : {digital} = oui ; si non → #fin]
            [Tâche : Plan média digital]
            [Si : {budget} ≥ 5 000 000 ; si oui → #comite]
            [Fin #fin]
            [Validation #comite : Comité ; qui : @lanceur ; si oui → #fin ; si non → #fin]
            TEXT);

        $checked = ProcessTemplates::checked($drawing);
        $nodes = array_column($checked['nodes'], null, 'type');
        $ifs = array_values(array_filter($checked['nodes'], static fn (array $node): bool => $node['type'] === 'if'));
        self::assertSame(['question' => 'digital', 'op' => '=', 'value' => 'oui'], $ifs[0]['config']);
        self::assertSame('{digital} = oui', $ifs[0]['label']);
        self::assertSame(['question' => 'budget', 'op' => '>=', 'value' => '5 000 000'], $ifs[1]['config']);
        $from = static fn (string $nodeId): array => array_column(array_filter(
            $checked['edges'],
            static fn (array $edge): bool => $edge['from'] === $nodeId,
        ), 'to', 'port');
        $task = $nodes['task']['id'];
        $end = $nodes['end']['id'];
        self::assertSame(['yes' => $task, 'no' => $end], $from($ifs[0]['id']));
        self::assertSame(['yes' => $nodes['approval']['id'], 'no' => $end], $from($ifs[1]['id']));

        $bad = $this->drawn("[Si : digital oui]\n[Fin]");
        self::assertSame('todo', $bad['nodes'][1]['type']);
    }

    /** 07/11: « démarre : » says what starts the process alone; « à la main » is nothing. */
    public function testStartsIsReadFromTheHead(): void
    {
        $starts = fn (string $value): ?array => ProcessTemplates::checked($this->drawn(
            "[Processus : P ; démarre : {$value}]\n[Tâche : Appeler]",
        ))['starts'];
        // Lot 1 of « Projets » (18/11): a client created reads as a Projet created.
        self::assertSame(['event' => 'folder.created', 'folder_type' => 'top'], $starts('quand un dossier client est créé'));
        self::assertSame(['event' => 'folder.created', 'folder_type' => 'top'], $starts('quand un projet est créé'));
        self::assertSame(['event' => 'folder.created', 'folder_type' => ''], $starts('quand un dossier est créé'));
        self::assertSame(['event' => 'meeting.transcribed', 'folder_type' => ''], $starts('quand une réunion est transcrite'));
        self::assertNull($starts('à la main'));
        // 08/12: a form or another tool starts it at its call address, on the folder said.
        self::assertSame(['event' => 'call', 'folder_type' => '', 'on' => 'Agence X / Prospects'], $starts("par adresse d'appel, sur Agence X / Prospects"));
        self::assertSame(['event' => 'call', 'folder_type' => '', 'on' => 'Prospects'], $starts('par un formulaire, sur Prospects'));
        self::assertNull($starts("par adresse d'appel"));

        $drawing = $this->drawn("[Processus : P ; démarre : quand un document arrive dans RH / Fiches]\n[Tâche : Lire]");
        self::assertSame('folder.document_added', ProcessTemplates::checked($drawing)['starts']['event']);
        // 08/11: « dans … » is built: kept, no warning.
        self::assertSame('RH / Fiches', ProcessTemplates::checked($drawing)['starts']['in']);
        self::assertNotContains('warn', array_column($drawing['notes'], 'level'));
    }

    /** 07/11: « Phase » groups the blocks it holds under a name; they run as written, one after the other. */
    public function testAPhaseGroupsTheBlocksItHolds(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : P]
            [Tâche : Qualifier ; qui : @lanceur]
            [Phase : Recommandation
              [Tâche #ecrire : Écrire la reco ; qui : @lanceur]
              [Validation : La reco ; qui : @lanceur ; si non → #ecrire]
            ]
            [Fin]
            TEXT);
        $checked = ProcessTemplates::checked($drawing);
        $phases = array_map(
            static fn (array $node): string => $node['label'] . '=' . ($node['config']['phase'] ?? ''),
            array_slice($checked['nodes'], 1, 3),
        );
        self::assertSame(['Qualifier=', 'Écrire la reco=Recommandation', 'La reco=Recommandation'], $phases);
        self::assertCount(5, $checked['nodes']);
    }

    /** 08/11: « Pour chaque » repeats the blocks it holds, one after the other, then goes on by « Then ». */
    public function testForEachHoldsTheBlocksItRepeats(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Entretiens ; au lancement, demander : candidats]
            [Pour chaque : {candidats} ; à la suite
              [Tâche : Appeler {candidats} ; qui : @lanceur]
              [Tâche : Noter {candidats} ; qui : @lanceur]
            ]
            [Fin]
            TEXT));
        $byLabel = array_column($checked['nodes'], 'id', 'label');
        $each = $checked['nodes'][1];
        self::assertSame(['each', '{candidats}', ['list' => 'candidats', 'mode' => 'one_by_one']], [
            $each['type'], $each['label'], $each['config'],
        ]);
        $arrows = array_map(
            static fn (array $edge): string => $edge['from'] . ' ' . $edge['port'] . ' ' . $edge['to'],
            $checked['edges'],
        );
        $call = $byLabel['Appeler {candidats}'];
        $note = $byLabel['Noter {candidats}'];
        self::assertContains($each['id'] . ' next ' . $call, $arrows);
        self::assertContains($call . ' next ' . $note, $arrows);
        self::assertContains($each['id'] . ' after ' . $byLabel[''], $arrows);
        self::assertCount(0, array_filter($checked['edges'], static fn (array $edge): bool => $edge['from'] === $note));
    }

    /** 08/11: « Dossier » makes its subfolders and puts the folder in a team; it must do something. */
    public function testTheFolderBlockIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Prospect]
            [Dossier : Préparer le dossier ; sous-dossiers : Brief, Budget, brief ; ranger dans : Ventes]
            [Fin]
            TEXT));
        $folder = array_column($checked['nodes'], null, 'label')['Préparer le dossier'];
        self::assertSame('folder', $folder['type']);
        self::assertSame(['Brief', 'Budget'], $folder['config']['subfolders']);
        self::assertSame('Ventes', $folder['config']['team']);

        $this->expectException(ValidationException::class);
        ProcessTemplates::checked($this->drawn("[Processus : Vide]
[Dossier : Rien]
[Fin]"));
    }

    /** 08/11: « si pas de réponse » says the way on once the client's delay is over. */
    public function testTheClientSilenceIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Offre]
            [Avis du client : L'offre ; délai : 5 jours ; si pas de réponse : modifications demandées ; si retard : @lanceur]
            [Fin]
            TEXT));
        $client = array_column($checked['nodes'], null, 'label')['L\'offre'];
        self::assertSame('client', $client['type']);
        self::assertSame(['due_days' => 5, 'silent' => 'no', 'late_who' => ['type' => 'launcher', 'id' => null]], $client['config']);
    }

    /**
     * 19/11: the answer awaited is anyone's the process names, not only the client's: « [Réponse attendue : … ; de :
     * l'assureur] » keeps whose; the old « Avis du client » still reads, with no one named.
     */
    public function testAnAnswerIsAwaitedFromWhoeverIsNamed(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Devis assurance]
            [Réponse attendue : Le tarif ; de : l'assureur ; délai : 7 jours ; si pas de réponse : refus]
            [Avis du client : L'offre]
            [Fin]
            TEXT));
        $nodes = array_column($checked['nodes'], null, 'label');
        self::assertSame('client', $nodes['Le tarif']['type']);
        self::assertSame(['from' => "l'assureur", 'due_days' => 7, 'silent' => 'refused'], $nodes['Le tarif']['config']);
        self::assertSame('client', $nodes['L\'offre']['type']);
        self::assertSame([], $nodes['L\'offre']['config']);
    }

    /** 08/11: « [Phase : X ; délai : 10 jours ; si retard : @lanceur …] » keeps the phase's deadline. */
    public function testAPhaseDeadlineIsRead(): void
    {
        $drawing = $this->drawn(<<<'TEXT'
            [Processus : Reco]
            [Phase : Recommandation ; délai : 10 jours ; si retard : → @lanceur
              [Tâche : Écrire la reco ; qui : @lanceur]
            ]
            [Fin]
            TEXT);
        $checked = ProcessTemplates::checked($drawing);
        self::assertSame(
            [['name' => 'Recommandation', 'due_days' => 10, 'late_who' => ['type' => 'launcher', 'id' => null]]],
            $checked['phases'],
        );
        self::assertNotContains('warn', array_column($drawing['notes'], 'level'));
    }

    /** 08/11: « Demander » asks on the way; a « Pour chaque » after it may go through its answer. */
    public function testAskIsReadAndFeedsForEach(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Entretiens]
            [Demander : Les candidats retenus ; qui : @lanceur ; questions : Candidats]
            [Pour chaque : {Candidats}
              [Tâche : Voir {Candidats} ; qui : @lanceur]
            ]
            [Fin]
            TEXT));
        $ask = array_column($checked['nodes'], null, 'label')['Les candidats retenus'];
        self::assertSame('ask', $ask['type']);
        self::assertSame([['label' => 'Candidats', 'type' => 'text']], $ask['config']['questions']);
        self::assertFalse(ProcessTemplates::hasTodo($checked));
    }

    /** Verrou 2 (07/12): « rend » names what an Agent hands on; a « Si » after it may decide on it. */
    public function testAnAgentHandsOnWhatItWasAskedForAndAnIfDecidesOnIt(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Qualification]
            [Agent : Qualifier ; agent : @lecteur de brief ; consigne : « Qualifie le prospect » ; rend : Statut (Gagné / Perdu), Montant, Relancer oui/non]
            [Si : {Statut} = Perdu ; si oui → #fin ; si non → #suite]
            [Tâche #suite : Chiffrer {Montant} ; qui : @lanceur]
            [Fin #fin]
            TEXT));
        $agent = array_column($checked['nodes'], null, 'label')['Qualifier'];
        self::assertSame([
            ['label' => 'Statut', 'type' => 'choice', 'options' => ['Gagné', 'Perdu']],
            ['label' => 'Montant', 'type' => 'text'],
            ['label' => 'Relancer', 'type' => 'yesno'],
        ], $agent['config']['gives']);
    }

    /** Written so by the Chat on 29/12 (files[0].name), and a list sent as it is: neither is a block inside the block. */
    public function testBracketsOfAPathOrOfAValueAreNotABlock(): void
    {
        $read = ProcessTags::read('[Action : Chercher ; outil : Google Drive / GOOGLEDRIVE_FIND_FILE ; avec : ids = « ["a", "b"] » ; '
            . 'rend : Nom = files[0].name, Parent = files[0].parents[1]]');

        self::assertSame([], $read['notes']);
        $step = $read['segments'][0]['step'];
        self::assertSame('action', $step['type']);
        self::assertSame(['files.0.name', 'files.0.parents.1'], array_column($step['gives'], 'path'));
        self::assertSame('["a", "b"]', $step['with']['ids']);
        self::assertSame('todo', ProcessTags::read('[Action : Chercher [Tâche : Autre]]')['segments'][0]['step']['type']);
    }

    /** 08/12: an « Action » names an application and its action, writes its fields with answers, hands on fields of its answer. */
    public function testAnActionIsReadWithItsFieldsAndWhatItHandsOn(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Devis ; au lancement, demander : Nom]
            [Action : Créer le brouillon ; outil : Outlook / OUTLOOK_CREATE_DRAFT ; avec : subject = « Devis {Nom} ; urgent » | body = « Bonjour | merci » ; accord : oui ; rend : Brouillon = id, Lien = webLink ; si échec → #fin]
            [Tâche : Relire {Brouillon} ; qui : @lanceur]
            [Fin #fin]
            TEXT));
        $action = array_column($checked['nodes'], null, 'label')['Créer le brouillon'];
        self::assertSame('action', $action['type']);
        self::assertSame(['app' => 'Outlook', 'action' => 'OUTLOOK_CREATE_DRAFT'], $action['config']['tool']);
        self::assertSame(['subject' => 'Devis {Nom} ; urgent', 'body' => 'Bonjour | merci'], $action['config']['arguments']);
        self::assertTrue($action['config']['approve']);
        self::assertSame([
            ['label' => 'Brouillon', 'type' => 'text', 'path' => 'id'],
            ['label' => 'Lien', 'type' => 'text', 'path' => 'webLink'],
        ], $action['config']['gives']);
        $end = array_column($checked['nodes'], 'id', 'type')['end'];
        self::assertContains(['from' => $action['id'], 'to' => $end, 'port' => 'failed'], array_map(
            static fn (array $edge): array => array_intersect_key($edge, ['from' => 1, 'to' => 1, 'port' => 1]),
            $checked['edges'],
        ));
        self::assertFalse(ProcessTemplates::hasTodo($checked));
        // The fields take the answers when the step starts.
        $filled = \Presentation\Services\ProcessSteps::filled($action, [['label' => 'Nom', 'type' => 'text', 'value' => 'ACME']]);
        self::assertSame('Devis ACME ; urgent', $filled['config']['arguments']['subject']);
        self::assertSame('42', \Presentation\Services\ProcessActions::at(['value' => [['id' => 42]]], 'value.0.id'));
    }

    /** 08/11: « quand : dans 2 jours à 16 h » plans a meeting; « quand » elsewhere still waits for an event. */
    public function testAMeetingDateIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Lancement]
            [Réunion : Lancement ; qui : @lanceur ; quand : dans 2 jours à 16 h]
            [Réunion : Point ; qui : @lanceur ; quand : demain]
            [Fin]
            TEXT));
        $nodes = array_column($checked['nodes'], null, 'label');
        self::assertSame(['days' => 2, 'hour' => 16], $nodes['Lancement']['config']['meet']);
        self::assertSame(['days' => 1, 'hour' => 10], $nodes['Point']['config']['meet']);
    }

    /** 08/11: « modèle : Brief de projet » makes the document from an Editor model. */
    public function testADocumentModelIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Brief]
            [Document : Le brief ; qui : @lanceur ; modèle : « Brief de projet »]
            [Fin]
            TEXT));
        self::assertSame('Brief de projet', array_column($checked['nodes'], null, 'label')['Le brief']['config']['template']);
    }

    /** 08/11: « démarre : chaque mois à partir du 01/12/2026, sur RH / Paie ». */
    public function testStartingOnADateIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Paie ; démarre : chaque mois à partir du 01/12/2026, sur RH / Paie]
            [Tâche : Préparer la paie ; qui : @lanceur]
            [Fin]
            TEXT));
        self::assertSame(
            [
                'event' => 'schedule', 'folder_type' => '', 'at' => '2026-12-01', 'time' => '08:00', 'every' => 'month',
                'on' => 'RH / Paie', 'timezone' => 'UTC',
            ],
            $checked['starts'],
        );
    }

    /**
     * 30/12: the hour of a process on a date, as people write it, French or English; a folder keeps its own words.
     *
     * @dataProvider hours
     */
    public function testTheHourOfADateIsRead(string $written, string $time, string $folder): void
    {
        $drawn = $this->drawn("[Processus : Paie ; démarre : {$written}]\n[Tâche : Payer ; qui : @lanceur]\n[Fin]");
        $starts = ProcessTemplates::checked($drawn)['starts'];
        self::assertSame(['2026-12-01', $time, $folder], [$starts['at'], $starts['time'], $starts['on']]);
    }

    /** @return list<array{string, string, string}> */
    public static function hours(): array
    {
        return [
            ['le 01/12/2026 à 14:30, sur RH / Paie', '14:30', 'RH / Paie'],
            ['chaque semaine à partir du 01/12/2026 à 7 h, sur Paie', '07:00', 'Paie'],
            ['chaque mois à partir du 01/12/2026 à 18h05, sur Point à 9h', '18:05', 'Point à 9h'],
            ['le 01/12/2026, sur Paie, à 14 h 30', '14:30', 'Paie'],
            ['on 01/12/2026 at 14:30, on Payroll', '14:30', 'Payroll'],
        ];
    }

    /** 30/12: an hour that does not exist is refused, never turned into another. */
    public function testAnHourThatDoesNotExistIsRefused(): void
    {
        $this->expectException(\Presentation\Validation\ValidationException::class);
        ProcessTemplates::starts(['event' => 'schedule', 'at' => '2026-12-01', 'time' => '25:00', 'on' => 'Paie']);
    }

    /** 08/11: « démarre : quand un document arrive dans RH / Fiches de poste » keeps the folder. */
    public function testStartingInOneFolderIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Fiche ; démarre : quand un document arrive dans RH / Fiches de poste]
            [Tâche : Relire la fiche ; qui : @lanceur]
            [Fin]
            TEXT));
        self::assertSame(['event' => 'folder.document_added', 'folder_type' => '', 'in' => 'RH / Fiches de poste'], $checked['starts']);
    }

    /** 08/11: « dès que 2 sont finis » is read on a « Pour chaque ». */
    public function testForEachEnoughIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Entretiens ; au lancement, demander : Candidats]
            [Pour chaque : {Candidats} ; dès que 2 sont finis
              [Tâche : Voir {Candidats} ; qui : @lanceur]
            ]
            [Fin]
            TEXT));
        $each = array_values(array_filter($checked['nodes'], static fn (array $node): bool => $node['type'] === 'each'))[0];
        self::assertSame(2, $each['config']['enough']);
    }

    /** 08/11: « quand : document ajouté » opens a step on an event of the folder. */
    public function testAStepThatOpensWhenIsRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Devis]
            [Tâche : Lancer la production ; qui : @lanceur ; quand : un document ajouté]
            [Fin]
            TEXT));
        $task = array_column($checked['nodes'], null, 'label')['Lancer la production'];
        self::assertSame('folder.document_added', $task['config']['when']);
    }

    /** 08/11: « facultatif », « à la demande » and « Jalon » are read. */
    public function testOptionalOnDemandAndMilestoneAreRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Arrivée]
            [Tâche : Commander un ordinateur ; qui : @lanceur ; facultatif : oui]
            [Tâche : Former au CRM ; qui : @lanceur ; à la demande : oui]
            [Jalon : Entretiens terminés]
            [Fin]
            TEXT));
        $nodes = array_column($checked['nodes'], null, 'label');
        self::assertTrue($nodes['Commander un ordinateur']['config']['optional']);
        self::assertTrue($nodes['Former au CRM']['config']['on_demand']);
        self::assertSame('milestone', $nodes['Entretiens terminés']['type']);
        self::assertFalse(ProcessTemplates::hasTodo($checked));
    }

    /** 08/11: « Réunion » and « Document » are tasks the folder's meeting or document ends. */
    public function testMeetingAndDocumentAreRead(): void
    {
        $checked = ProcessTemplates::checked($this->drawn(<<<'TEXT'
            [Processus : Brief]
            [Réunion : Éclaircir le brief ; qui : @lanceur ; compte rendu : automatique ; délai : 3 jours]
            [Document : Le brief signé ; qui : @lanceur]
            [Fin]
            TEXT));
        $nodes = array_column($checked['nodes'], null, 'label');
        self::assertSame('meeting', $nodes['Éclaircir le brief']['type']);
        self::assertSame(3, $nodes['Éclaircir le brief']['config']['due_days']);
        self::assertSame('document', $nodes['Le brief signé']['type']);
        self::assertSame('launcher', $nodes['Le brief signé']['config']['who']['type']);
    }

    /** A block or setting not built yet is drawn in red, kept with its text: never dropped in silence. */
    public function testWhatIsNotBuiltYetIsKeptInRedAndSaid(): void
    {
        $text = <<<'TEXT'
            [Processus : Prospect ; lancé par : @Business Developer]
            [Choix : Quelle BU ? ; qui : @DGA ; si « Corporate » → #brief ; si « Pas de suite » → #stop]
            [Tâche #brief : Lire le brief ; avec : @SP ; relance : tous les 3 jours]
            [Validation : Les visuels ; type : 2 sur 3 ; qui : @BUM, @DGA]
            [Sous-processus : Entretien]
            [Fin #stop]
            TEXT;

        $drawing = $this->drawn($text);
        $nodes = array_column($drawing['nodes'], null, 'label');
        $notes = array_column($drawing['notes'], 'level');

        self::assertSame('choice', $nodes['Quelle BU ?']['type']);
        self::assertSame('task', $nodes['Lire le brief']['type']);
        self::assertSame('todo', $nodes['Les visuels']['type']);
        self::assertSame('todo', $nodes['Entretien']['type']);
        self::assertSame(2, count(array_keys($notes, 'todo', true)));
        // « Business Developer » is no position here, avec: noted, left out (relance is read since 06/11).
        self::assertGreaterThanOrEqual(3, count(array_keys($notes, 'warn', true)));

        self::assertTrue(ProcessTemplates::hasTodo(ProcessTemplates::checked($drawing)));
    }

    /** 06/11, lot 2: an approval by several people says how they answer; without « type : » it stays red. */
    public function testAnApprovalBySeveralPeopleSaysHowTheyAnswer(): void
    {
        $text = <<<'TEXT'
            [Processus : Visuels]
            [Validation : Les visuels ; type : en chaîne ; qui : @BUM, @Awa Koné, @lanceur ; si non → #fin]
            [Validation : Le budget ; qui : @BUM ; type : premier]
            [Fin #fin]
            TEXT;

        $kept = ProcessTemplates::checked($this->drawn($text));
        $nodes = array_column($kept['nodes'], null, 'label');

        self::assertSame('chain', $nodes['Les visuels']['config']['mode']);
        self::assertSame(['type' => 'position', 'id' => 'pos-bum'], $nodes['Les visuels']['config']['who']);
        self::assertSame(
            [['type' => 'user', 'id' => 'user-awa'], ['type' => 'launcher', 'id' => null]],
            $nodes['Les visuels']['config']['others'],
        );
        self::assertSame('first', $nodes['Le budget']['config']['mode']);
        self::assertFalse(ProcessTemplates::hasTodo($kept));

        self::assertSame('todo', $this->drawn('[Validation : X ; qui : @BUM, @lanceur]')['nodes'][1]['type']);
        // Since 07/11 a task for several people gives a task to each.
        self::assertSame('task', $this->drawn('[Tâche : X ; qui : @BUM, @lanceur]')['nodes'][1]['type']);
        // One person drops the others: nobody else is asked.
        $one = ProcessTemplates::checked(['name' => 'P', 'nodes' => [
            ['id' => 'start', 'type' => 'start'],
            ['id' => 'ok', 'type' => 'approval', 'config' => [
                'who' => ['type' => 'launcher'], 'mode' => 'one', 'others' => [['type' => 'user', 'id' => 'u2']],
            ]],
            ['id' => 'end', 'type' => 'end'],
        ], 'edges' => [['from' => 'start', 'to' => 'ok'], ['from' => 'ok', 'to' => 'end', 'port' => 'yes']]]);
        self::assertSame([], $one['nodes'][1]['config']['others']);
    }

    /** 05/11, lot 2: a choice is a person's pick among named answers, each with its own arrow. */
    public function testAChoiceHasOneArrowPerAnswer(): void
    {
        $text = <<<'TEXT'
            [Processus : Prospect]
            [Choix : Quelle BU ? ; qui : @BUM ; délai : 2 jours ; si « Corporate » → #brief ; si « Grande conso » → #brief ; si « Pas de suite » → #stop]
            [Tâche #brief : Lire le brief]
            [Fin #stop]
            TEXT;

        $kept = ProcessTemplates::checked($this->drawn($text));
        $choice = array_column($kept['nodes'], null, 'label')['Quelle BU ?'];

        self::assertSame(['Corporate', 'Grande conso', 'Pas de suite'], $choice['config']['options']);
        self::assertSame(['type' => 'position', 'id' => 'pos-bum'], $choice['config']['who']);
        self::assertSame(2, $choice['config']['due_days']);
        $arrows = self::arrows($kept);
        self::assertContains('Quelle BU ?>Lire le brief:option-0', $arrows);
        self::assertContains('Quelle BU ?>Lire le brief:option-1', $arrows);
        self::assertContains('Quelle BU ?>:option-2', $arrows);
        self::assertSame(['Corporate', 'Grande conso', 'Pas de suite'], array_column(array_filter(
            $kept['edges'],
            static fn (array $edge): bool => $edge['from'] === $choice['id'],
        ), 'label'));
        self::assertFalse(ProcessTemplates::hasTodo($kept));

        // One answer only is not a choice: kept in red.
        $one = $this->drawn('[Choix : Quoi ? ; si « A »]');
        self::assertSame('todo', $one['nodes'][1]['type']);
    }

    public function testADesignationGivesARoleThatLaterBlocksAreGivenTo(): void
    {
        $text = <<<'TEXT'
            [Processus : Prospect]
            [Désigner : Qui mène la reco ? ; qui : @BUM ; parmi : @Strategic Planner, @lanceur ; devient : @responsable reco]
            [Tâche : Envoyer le brief ; qui : @responsable reco]
            TEXT;

        $kept = ProcessTemplates::checked($this->drawn($text));
        $nodes = array_column($kept['nodes'], null, 'label');

        $designate = $nodes['Qui mène la reco ?'];
        self::assertSame('designate', $designate['type']);
        self::assertSame(['type' => 'position', 'id' => 'pos-bum'], $designate['config']['who']);
        self::assertSame(
            [['type' => 'position', 'id' => 'pos-sp'], ['type' => 'launcher', 'id' => null]],
            $designate['config']['among'],
        );
        self::assertSame('responsable reco', $designate['config']['becomes']);
        self::assertSame(['type' => 'role', 'id' => 'responsable reco'], $nodes['Envoyer le brief']['config']['who']);
        self::assertFalse(ProcessTemplates::hasTodo($kept));

        // Without « becomes », nobody would know who the role is: kept in red.
        $half = $this->drawn('[Désigner : Qui ? ; parmi : @BUM]');
        self::assertSame('todo', $half['nodes'][1]['type']);
    }

    /** 06/11, lot 2: « the first to come » holds the blocks it waits for, each with its own arrow. */
    public function testTheFirstToComeStartsItsBlocksAndEachGoesItsOwnWay(): void
    {
        $text = <<<'TEXT'
            [Processus : Recrutement]
            [Tâche : Envoyer la promesse ; qui : @lanceur]
            [Le premier qui arrive : Promesse ou relance
              [Attendre : un document ajouté] → #arrivee
              [Attendre : 7 jours] → #relance
            ]
            [Tâche #relance : Relancer la recrue ; qui : @lanceur ; → #arrivee]
            [Tâche #arrivee : Préparer l'arrivée ; qui : @lanceur]
            TEXT;

        $kept = ProcessTemplates::checked($this->drawn($text));
        $nodes = array_column($kept['nodes'], null, 'label');

        self::assertSame('race', $nodes['Promesse ou relance']['type']);
        self::assertSame(['event' => 'folder.document_added'], $nodes['un document ajouté']['config']);
        self::assertSame(['days' => 7, 'hours' => 0], $nodes['7 jours']['config']);
        $arrows = self::arrows($kept);
        self::assertContains('Envoyer la promesse>Promesse ou relance:next', $arrows);
        self::assertContains('Promesse ou relance>un document ajouté:next', $arrows);
        self::assertContains('Promesse ou relance>7 jours:next', $arrows);
        self::assertContains("un document ajouté>Préparer l'arrivée:next", $arrows);
        self::assertContains('7 jours>Relancer la recrue:next', $arrows);
        self::assertNotContains('un document ajouté>7 jours:next', $arrows);
        self::assertFalse(ProcessTemplates::hasTodo($kept));

        // Without an arrow, a block goes on to what is written after the whole tag.
        $plain = self::arrows(ProcessTemplates::checked($this->drawn(
            "[Processus : P]\n[Le premier qui arrive : [Attendre : 2 jours] ; [Attendre : une tâche terminée]]\n"
                . '[Tâche : Suite]',
        )));
        self::assertContains('2 jours>Suite:next', $plain);
        self::assertContains('une tâche terminée>Suite:next', $plain);

        // As the drawing is written back to text (process-text.test.js), read again the same way.
        $back = self::arrows(ProcessTemplates::checked($this->drawn(implode("\n", [
            '[Process : Promesse]', '',
            '[The first to come : Promesse ou relance',
            '  [Wait ; for : a document added ; → #preparer-l]',
            '  [Wait ; for : 7 days ; → #relancer]',
            ']',
            '[Task #relancer : Relancer ; who : @launcher ; → #preparer-l]',
            '[Task #preparer-l : Préparer l’arrivée ; who : @launcher]',
            '[End]',
        ]))));
        // The two waits have no title of their own: their arrows read « >… ».
        self::assertSame(
            ['Promesse ou relance>:next', 'Promesse ou relance>:next', '>Préparer l’arrivée:next', '>Relancer:next',
                'Relancer>Préparer l’arrivée:next', 'Préparer l’arrivée>:next'],
            array_values($back),
        );

        // One block only is no race: kept in red.
        self::assertSame('todo', $this->drawn('[Le premier qui arrive : [Attendre : 2 jours]]')['nodes'][1]['type']);
    }

    /** 07/11, lot 3: « at the same time » starts its blocks; the block after the tag waits for all of them. */
    public function testAtTheSameTimeWaitsForAllItsBlocks(): void
    {
        $text = <<<'TEXT'
            [Processus : Recommandation]
            [Tâche : Écrire la recommandation ; qui : @lanceur]
            [En même temps : attendre toutes ; Production
              [Tâche : Préparer le plan média ; qui : @lanceur]
              [Tâche #visuels : Créer les visuels ; qui : @lanceur]
            ]
            [Validation : Les visuels ; qui : @lanceur ; si non → #visuels]
            TEXT;

        $kept = ProcessTemplates::checked($this->drawn($text));
        $nodes = array_column($kept['nodes'], null, 'label');

        self::assertSame('together', $nodes['Production']['type']);
        $arrows = self::arrows($kept);
        self::assertContains('Écrire la recommandation>Production:next', $arrows);
        self::assertContains('Production>Préparer le plan média:next', $arrows);
        self::assertContains('Production>Créer les visuels:next', $arrows);
        self::assertContains('Production>Les visuels:after', $arrows);
        self::assertNotContains('Préparer le plan média>Créer les visuels:next', $arrows);
        self::assertNotContains('Créer les visuels>Les visuels:next', $arrows);
        self::assertFalse(ProcessTemplates::hasTodo($kept));

        // As the drawing is written back to text (process-text.test.js), read again the same way.
        $back = self::arrows(ProcessTemplates::checked($this->drawn(implode("\n", [
            '[Process : R]',
            '[At the same time : wait for all ; Production',
            '  [Task : A ; who : @launcher]',
            '  [Task : B ; who : @launcher]',
            ']',
            '[Task : Relire ; who : @launcher]',
        ]))));
        self::assertContains('Production>Relire:after', $back);
        self::assertContains('Production>A:next', $back);
        self::assertNotContains('A>B:next', $back);

        // « attendre la première » is a « first to come ».
        $first = $this->drawn("[En même temps : attendre la première\n[Attendre : 2 jours]\n[Attendre : 7 jours]\n]");
        self::assertSame('race', $first['nodes'][1]['type']);
    }

    /** 06/11, lot 2: a reminder, someone told when late, people forbidden, several people told. */
    public function testRemindersLatenessAndForbiddenPeopleAreRead(): void
    {
        $text = <<<'TEXT'
            [Processus : Ouvrir le poste]
            [Validation : Ouvrir le poste ; qui : @BUM ; délai : 2 jours ; relance : tous les 3 jours ;
              si retard : → @Awa Koné ; interdit : @lanceur]
            [Attendre : un document ajouté ; relance : chaque jour → @lanceur]
            [Prévenir : C'est ouvert ; qui : @BUM, @Strategic Planner ; message : « Le poste est ouvert. »]
            [Tâche : Publier ; qui : @lanceur ; si retard : → @BUM ; relance : chaque lundi]
            TEXT;

        $drawing = $this->drawn($text);
        $kept = ProcessTemplates::checked($drawing);
        $nodes = array_column($kept['nodes'], null, 'label');

        $open = $nodes['Ouvrir le poste']['config'];
        self::assertSame(3, $open['remind_days']);
        self::assertArrayNotHasKey('remind_who', $open);
        self::assertSame(['type' => 'user', 'id' => 'user-awa'], $open['late_who']);
        self::assertSame([['type' => 'launcher', 'id' => null]], $open['forbidden']);
        self::assertSame(1, $nodes['un document ajouté']['config']['remind_days']);
        self::assertSame(['type' => 'launcher', 'id' => null], $nodes['un document ajouté']['config']['remind_who']);
        self::assertSame([['type' => 'position', 'id' => 'pos-sp']], $nodes["C'est ouvert"]['config']['others']);
        // No due date: « if late » is left out and said; « every Monday » is not a number of days.
        self::assertArrayNotHasKey('late_who', $nodes['Publier']['config']);
        self::assertArrayNotHasKey('remind_days', $nodes['Publier']['config']);
        $warnings = array_filter($drawing['notes'], static fn (array $note): bool => $note['level'] === 'warn');
        self::assertCount(2, $warnings);
        self::assertFalse(ProcessTemplates::hasTodo($kept));
    }

    public function testARoleNoDesignationGivesIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        ProcessTemplates::checked([
            'name' => 'P',
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                ['id' => 'brief', 'type' => 'task', 'label' => 'Brief', 'config' => [
                    'who' => ['type' => 'role', 'id' => 'responsable reco'],
                ]],
                ['id' => 'end', 'type' => 'end'],
            ],
            'edges' => [['from' => 'start', 'to' => 'brief'], ['from' => 'brief', 'to' => 'end']],
        ]);
    }

    public function testAnArrowLeavingAChoiceNamesOneOfItsAnswers(): void
    {
        $this->expectException(ValidationException::class);
        ProcessTemplates::checked([
            'name' => 'P',
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                ['id' => 'c', 'type' => 'choice', 'label' => 'Q', 'config' => [
                    'who' => ['type' => 'launcher'], 'options' => ['A', 'B'],
                ]],
                ['id' => 'end', 'type' => 'end'],
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'c', 'port' => 'next'],
                ['from' => 'c', 'to' => 'end', 'port' => 'option-2'],
            ],
        ]);
    }

    public function testANameThatMatchesNothingIsSaid(): void
    {
        $drawing = $this->drawn("[Tâche : Relire ; qui : @Directrice inventée]\n[Agent : Résumer ; agent : @Fantôme ; consigne : « Résume »]\n[Tâche : Fin ; → #nulle-part]");
        $texts = implode(' | ', array_column($drawing['notes'], 'text'));

        self::assertStringContainsString('Directrice inventée', $texts);
        self::assertStringContainsString('Fantôme', $texts);
        self::assertStringContainsString('nulle-part', $texts);
    }

    public function testTheFreeSentencesAreSplicedWhereTheyWereWritten(): void
    {
        $read = ProcessTags::read("Quand un prospect arrive, on l'accueille.\n[Tâche #ok : Ouvrir le dossier]\nPuis on le relance.\n[Fin]");
        $segments = array_map(static fn (array $segment): string => isset($segment['step']) ? 'step' : 'prose', $read['segments']);
        self::assertSame(['prose', 'step', 'prose', 'step'], $segments);

        $spliced = (new ReflectionClass(ProcessDrafts::class))->getMethod('spliced');
        $steps = $spliced->invoke(null, $read['segments'], [
            [],
            [['id' => 'ok', 'type' => 'task', 'label' => 'Relancer', 'then' => 'ok']],
        ]);

        self::assertSame(['Ouvrir le dossier', 'Relancer', ''], array_column($steps, 'label'));
        self::assertSame('p1-ok', $steps[1]['id']);
    }

    /** The text the editor writes back from a drawing (process-text.jsx) is read into the same drawing. */
    public function testTheTextWrittenBackFromADrawingIsReadAgain(): void
    {
        $text = <<<'TEXT'
            [Process : Prospect]

            [Agent #lire-le : Lire le brief ; agent : @Lecteur de brief ; instruction : « Liste "ce qui" manque »]
            [Approval : La Big Idea ; who : @BUM ; due : 2 days ; if yes → #wait ; if no → #lire-le]
            [Wait #wait ; for : 26 hours]
            [Notify : Dire ; who : @launcher ; message : « C'est fait »]
            [Wait : Attendre la réunion ; for : a meeting transcribed]
            [End]
            TEXT;

        $drawing = $this->drawn($text);
        $nodes = array_column($drawing['nodes'], null, 'label');

        self::assertSame('Prospect', $drawing['name']);
        self::assertSame('Liste "ce qui" manque', $nodes['Lire le brief']['config']['prompt']);
        $waits = array_values(array_filter($drawing['nodes'], static fn (array $node): bool => $node['type'] === 'wait'));
        self::assertSame(['days' => 1, 'hours' => 2], $waits[0]['config']);
        self::assertSame(['event' => 'meeting.transcribed'], $nodes['Attendre la réunion']['config']);
        self::assertContains('La Big Idea>Lire le brief:no', self::arrows($drawing));
        self::assertSame([], array_filter($drawing['notes'], static fn (array $note): bool => $note['level'] !== 'ok'));
    }

    /** Seen on the recette (05/11): for a stray « @ » the AI drew the tagged steps again. */
    public function testTheAiNeverDoublesATaggedStep(): void
    {
        $read = ProcessTags::read("Quand un prospect arrive, on ouvre son dossier.\n[Tâche #reco : Écrire la reco]\n[Choix : Quelle BU ?]\n[Fin #fin]\n@");
        self::assertCount(1, array_filter(array_column($read['segments'], 'prose')));

        $spliced = (new ReflectionClass(ProcessDrafts::class))->getMethod('spliced');
        $steps = $spliced->invoke(null, $read['segments'], [[
            ['id' => 'open', 'type' => 'task', 'label' => 'Ouvrir le dossier'],
            ['id' => 'again', 'type' => 'task', 'label' => 'écrire la reco'],
            ['id' => 'bu', 'type' => 'todo', 'label' => 'Autre chose'],
            ['id' => 'end', 'type' => 'end', 'label' => 'Fin'],
        ]]);

        self::assertSame(['Ouvrir le dossier', 'Écrire la reco', 'Quelle BU ?', ''], array_column($steps, 'label'));
    }

    /** A long process wraps onto several lines: with the text open, the drawing stays readable. */
    public function testALongProcessWrapsOntoSeveralLines(): void
    {
        $text = implode("
", array_map(static fn (int $i): string => "[Tâche : Étape $i]", range(1, 10)));
        $nodes = $this->drawn($text . "
[Fin]")['nodes'];
        $xs = array_column($nodes, 'x');
        $ys = array_column($nodes, 'y');

        self::assertLessThanOrEqual(900, max($xs));
        self::assertCount(count($nodes), array_unique(array_map(
            static fn (int $x, int $y): string => $x . ',' . $y,
            $xs,
            $ys,
        )));
        self::assertGreaterThan(0, max($ys));
    }

    public function testTextWithoutTagsStillGoesToTheAi(): void
    {
        self::assertFalse(ProcessTags::has('Quand un client signe, le chef de projet ouvre le projet.'));
        self::assertTrue(ProcessTags::has('[Tâche : Ouvrir]'));
        self::assertTrue(ProcessTags::has('[validation #ok]'));
    }

    public function testAProcessWithARedBlockIsNotLaunched(): void
    {
        $kept = ProcessTemplates::checked($this->drawn("[Processus : P]\n[Sous-processus : Brief éclairci]"));

        self::assertTrue(ProcessTemplates::hasTodo($kept));
        $this->expectException(ValidationException::class);
        ProcessTemplates::checked(['name' => 'P', 'nodes' => [['id' => 'x', 'type' => 'teleport']], 'edges' => []]);
    }

    private function drawn(string $text): array
    {
        $drafts = (new ReflectionClass(ProcessDrafts::class))->newInstanceWithoutConstructor();
        $read = ProcessTags::read($text);
        $steps = array_values(array_filter(array_column($read['segments'], 'step')));
        $drawing = $drafts->shape(
            [
                'name' => $read['name'], 'description' => $read['description'], 'steps' => $steps,
                'launched_by' => $read['launched_by'], 'then' => $read['then'], 'ask' => $read['ask'],
                'starts' => $read['starts'], 'phases' => $read['phases'],
                'working_days' => $read['working_days'],
            ],
            self::POSITIONS,
            self::AGENTS,
            self::PEOPLE,
            [['id' => 'process-quote', 'name' => 'Devis']],
        );
        $drawing['notes'] = [...$read['notes'], ...$drawing['notes']];

        return $drawing;
    }

    private static function arrows(array $drawing): array
    {
        $labels = array_column($drawing['nodes'], 'label', 'id');

        return array_map(
            static fn (array $edge): string => $labels[$edge['from']] . '>' . $labels[$edge['to']] . ':' . $edge['port'],
            array_filter($drawing['edges'], static fn (array $edge): bool => $edge['from'] !== 'start'),
        );
    }
}
