<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\ProcessSheet;
use PHPUnit\Framework\TestCase;

/** The sheet of a process the chat writes (lot 1, 15/11): read as the pane shows it, kept to what can be made. */
final class ProcessSheetTest extends TestCase
{
    private const TEXT = <<<'TEXT'
[Processus : Arrivée d'un prospect ; description : Du premier contact au brief ; démarre : quand un projet est créé]
[Agent : Écrire le mail de brief ; agent : Agent Prospects ; consigne : Écris le mail de brief au contact du dossier]
[Validation : Valider le mail ; qui : @Yves Sieni]
[Tâche : Relire ; qui : @lanceur]
[Avis du client : Attendre le brief ; délai : 7 jours ; relance : 7 jours]
[Fin #fin]
TEXT;

    public function testTheSheetReadsAsAStartAndNumberedStepsWithWhoDoesEach(): void
    {
        $sheet = ProcessSheet::sheet(['text' => self::TEXT]);

        self::assertSame('Arrivée d\'un prospect', $sheet['name']);
        self::assertSame('Du premier contact au brief', $sheet['description']);
        self::assertSame('When a project is created', $sheet['starts']);
        self::assertSame(['agent', 'approval', 'task', 'client'], array_column($sheet['steps'], 'type'));
        self::assertSame('Whoever launches it', $sheet['steps'][2]['who']);
        self::assertSame('Agent Prospects', $sheet['steps'][0]['who']);
        self::assertSame('Yves Sieni', $sheet['steps'][1]['who']);
    }

    public function testOnlyAgentsThatDoNotExistYetAreMadeAndEachOnce(): void
    {
        $sheet = ProcessSheet::sheet(['text' => self::TEXT, 'new_agents' => [
            ['name' => 'Agent Prospects', 'role' => 'Commercial', 'instructions' => '1. Écris le mail de brief.'],
            ['name' => 'agent prospects', 'role' => 'Commercial', 'instructions' => 'Doublon'],
            ['name' => 'Assistant d’agence', 'instructions' => 'Existe déjà'],
            ['name' => 'Sans consigne', 'instructions' => ''],
        ]], ['Assistant d’agence']);

        self::assertSame(['Agent Prospects'], array_column($sheet['new_agents'], 'name'));
    }

    /** 30/12: whoever makes the process reads its date, its hour and its folder before, not only « on a date ». */
    public function testTheDateAndTheHourAreSaid(): void
    {
        $starts = 'chaque semaine à partir du 01/12/2026 à 14:30, sur RH / Paie';
        $sheet = ProcessSheet::sheet(['text' => "[Processus : Paie ; démarre : {$starts}]\n[Tâche : Payer]"]);
        self::assertSame('Every week from 01/12/2026 at 14:30, on RH / Paie', $sheet['starts']);
    }

    public function testAMethodWithoutStepsIsLeftOutAndOneWithStepsServesTheWholeWorkspace(): void
    {
        self::assertNull(ProcessSheet::sheet(['text' => self::TEXT, 'savoir_faire' => ['name' => 'Procédure']])['savoir_faire']);
        $method = ProcessSheet::sheet(['text' => self::TEXT, 'savoir_faire' => ['name' => 'Procédure', 'steps' => '1. Créer le dossier']])['savoir_faire'];
        self::assertTrue($method['shared']);
    }

    /** « Automatique la prochaine fois » (lot 6, 16/11): only what was done for real and changed something counts. */
    public function testTheWorkJustDoneCountsOnlyItsChangesMadeForReal(): void
    {
        $at = 10;
        $op = static function (string $name, string $status, array $more = []) use (&$at): array {
            // Read newest first, as the store gives them.
            return ['status' => $status, 'created_at' => $at--, 'payload' => ['name' => $name] + $more];
        };

        self::assertSame(['Déposer un livrable', 'Créer le dossier Kinkeliba Café'], ProcessSheet::changes([
            $op('read_in_portia', 'done', ['read_only' => true]),
            $op('write_in_portia', 'done', ['read_only' => false, 'context' => ['what' => 'Créer le dossier Kinkeliba Café']]),
            $op('write_in_portia', 'done', ['read_only' => false, 'context' => ['what' => 'Créer le dossier Kinkeliba Café']]),
            $op('deposit_deliverable', 'done', ['read_only' => false]),
            $op('write_in_portia', 'failed', ['read_only' => false, 'context' => ['what' => 'Raté']]),
            $op('write_in_portia', 'done', ['read_only' => false, 'simulated' => true, 'context' => ['what' => 'Essai']]),
            $op('write_in_portia', 'done', ['context' => ['what' => 'Avant le 16/11']]),
        ]));
    }

    /** 08/12: a connected software's action reads as words on the Chat's home, never as its code. */
    public function testAnApplicationActionReadsAsWords(): void
    {
        $done = static fn (array $payload): array => ['status' => 'done', 'created_at' => 1, 'payload' => ['read_only' => false] + $payload];

        self::assertSame(['Outlook · Create draft'], ProcessSheet::changes([$done(['name' => 'composio__outlook_create_draft'])]));
        self::assertSame(['Outlook · Create draft'], ProcessSheet::changes([$done(['name' => 'x', 'label' => 'Outlook · OUTLOOK_CREATE_DRAFT'])]));
    }

    public function testTheGuideNamesTheAgentsAlreadyAtWorkAndHowToWriteBlocks(): void
    {
        $guide = ProcessSheet::guide(['Assistant d’agence']);

        self::assertStringContainsString('- Assistant d’agence', $guide);
        self::assertStringContainsString('Types and their own settings', $guide);
    }

    public function testTheAmountSaidForANewAgentIsOnTheSheetElseTheUsualOne(): void
    {
        $agent = ['role' => '', 'instructions' => '1. Lire.'];
        $sheet = ProcessSheet::sheet(['text' => '[Processus : Essai]', 'new_agents' => [
            ['name' => 'Lecteur', 'run_budget' => 300] + $agent, ['name' => 'Rédacteur'] + $agent,
        ]]);

        self::assertEquals([300.0, (float) ProcessSheet::RUN_CREDITS], array_column($sheet['new_agents'], 'run_budget'));
    }
}
