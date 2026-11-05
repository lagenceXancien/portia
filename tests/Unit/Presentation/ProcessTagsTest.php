<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessDrafts;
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

    /** A block or setting not built yet is drawn in red, kept with its text: never dropped in silence. */
    public function testWhatIsNotBuiltYetIsKeptInRedAndSaid(): void
    {
        $text = <<<'TEXT'
            [Processus : Prospect ; lancé par : @Business Developer]
            [Choix : Quelle BU ? ; qui : @DGA ; si « Corporate » → #brief ; si « Pas de suite » → #stop]
            [Tâche #brief : Lire le brief ; avec : @SP ; relance : tous les 3 jours]
            [Validation : Les visuels ; type : en chaîne ; qui : @BUM, @DGA]
            [En même temps : attendre toutes
              [Tâche : Plan média]
              [Tâche : Visuels]
            ]
            [Fin #stop]
            TEXT;

        $drawing = $this->drawn($text);
        $nodes = array_column($drawing['nodes'], null, 'label');
        $notes = array_column($drawing['notes'], 'level');

        self::assertSame('todo', $nodes['Quelle BU ?']['type']);
        self::assertStringContainsString('si « Corporate » → #brief', $nodes['Quelle BU ?']['config']['tag']);
        self::assertContains('Quelle BU ?>Lire le brief:next', self::arrows($drawing));
        self::assertContains('Corporate', array_column($drawing['edges'], 'label'));
        self::assertSame('task', $nodes['Lire le brief']['type']);
        self::assertSame('todo', $nodes['Les visuels']['type']);
        self::assertSame('todo', $nodes['En même temps']['type']);
        self::assertSame(3, count(array_keys($notes, 'todo', true)));
        // lancé par, avec, relance: noted, left out.
        self::assertGreaterThanOrEqual(3, count(array_keys($notes, 'warn', true)));

        $kept = ProcessTemplates::checked($drawing);
        self::assertTrue(ProcessTemplates::hasTodo($kept));
        self::assertSame('Corporate', array_values(array_filter($kept['edges'], static fn (array $edge): bool => isset($edge['label'])))[0]['label']);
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
        $kept = ProcessTemplates::checked($this->drawn("[Processus : P]\n[Choix : Quoi ? ; si « A » ; si « B »]"));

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
            ['name' => $read['name'], 'description' => $read['description'], 'steps' => $steps],
            self::POSITIONS,
            self::AGENTS,
            self::PEOPLE,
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
