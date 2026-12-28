<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\{DocumentTemplates, ProcessClock, ProcessSimulation, ProcessSteps, ProcessTemplates, ProcessTrialCase};
use Tests\Support\ConnectedFlow;
use User\Domain\Entities\UserEntity;

/**
 * A whole process tried before it exists (lots D1 and D2, 28/12): the trial takes the path the real engine takes with
 * the same answers, and nothing of it reaches anything real.
 */
final class ProcessSimulationTest extends TestCase
{
    use ConnectedFlow;

    protected function setUp(): void
    {
        $this->boot();
        $this->agent('Assistant');
    }

    /** @return array<string,array{0:string,1:string,2:array<string,mixed>,3:callable(self):void}> */
    public static function pathsOfTheReference(): array
    {
        $given = ['Référence' => 'FAC-42', 'Brouillon' => 'BR-007'];

        return [
            'favourable' => ['success', '', $given, static function (self $test): void {
                $test->hands = [['État' => 'Valide']];
            }],
            'anomaly' => ['anomaly', '', $given, static function (self $test): void {
                $test->hands = [['État' => 'Anomalie']];
            }],
            'approval given' => ['success', ' ; accord : oui', $given, static function (self $test): void {
                $test->hands = [['État' => 'Valide']];
            }],
            'refusal' => ['refusal', ' ; accord : oui', $given, static function (self $test): void {
                $test->hands = [['État' => 'Valide']];
            }],
            'no reference' => ['missing', '', $given, static function (self $test): void {
                $test->hands = [['État' => 'Valide']];
                $test->says['REGISTRE_GET_PIECE'] = [['piece' => []]];
            }],
            'outage' => ['failure', '', $given, static function (self $test): void {
                $test->says['REGISTRE_GET_PIECE'] = [['successful' => false, 'error' => 'Indisponible']];
            }],
        ];
    }

    /** @dataProvider pathsOfTheReference */
    public function testTheTrialTakesThePathOfTheRealEngine(string $case, string $settings, array $given, callable $real): void
    {
        $text = self::sheetText($settings);
        $tried = $this->trial($text, $given, case: $case);

        $real($this);
        $run = $this->launched($text);
        for ($turn = 0; $turn < 5 && $run['status'] === 'active'; ++$turn) {
            foreach ($run['payload']['steps'] as $nodeId => $step) {
                if ($step['status'] === 'active') {
                    $isAsked = $run['payload']['nodes'][$nodeId]['type'] === 'action';
                    $run = $isAsked
                        ? $this->runs->decide($run, $nodeId, $this->owner, $case !== 'refusal', '')
                        : $this->runs->complete($run, $nodeId, $this->owner);
                    break;
                }
            }
        }

        $path = [];
        foreach ($run['payload']['history'] as $entry) {
            $node = ProcessSteps::filled($run['payload']['nodes'][$entry['node']], $run['payload']['answers']);
            $path[] = [$node['type'] === 'end' && $node['label'] === '' ? 'End' : $node['label'], $entry['port']];
        }
        self::assertSame(array_slice($path, 1), array_map(
            static fn (array $step): array => [$step['label'], $step['port']],
            $tried['steps'],
        ));
        self::assertSame($run['status'], $tried['state']);
        self::assertSame($settings !== '', in_array('no', array_merge(...array_map(
            static fn (array $step): array => $step['type'] === 'action' ? array_column($step['ends'], 'end') : [],
            $tried['steps'],
        )), true));
        self::assertSame($this->sent('REGISTRE_CREATE_DRAFT'), $this->wouldSend($tried, 'REGISTRE_CREATE_DRAFT'));
        // Why a step stopped is said in the same words, an outage excepted: it is the application's own.
        $reasons = array_values(array_filter(array_column($run['payload']['steps'], 'reason_detail')));
        if ($case !== 'failure') {
            self::assertSame($reasons, array_values(array_filter(array_column($tried['steps'], 'why'))));
        }
    }

    public function testNothingRealIsTouched(): void
    {
        $before = $this->rows();
        // Started on its own each week: the trial plans nothing.
        $planned = 'comptable ; démarre : chaque semaine à partir du 01/12/2026, sur RH / Paie]';
        $result = $this->simulated(str_replace('comptable]', $planned, self::sheetText()));

        self::assertSame(['success', 'anomaly', 'missing', 'failure'], array_column($result['cases'], 'name'));
        self::assertSame([], $this->calls);
        self::assertSame([], $this->tasks);
        self::assertSame([], $this->asked);
        self::assertSame($before, $this->rows());
        self::assertSame(0, ProcessClock::ahead());
    }

    public function testEachPassageSaysWhatItReadsSendsAndGives(): void
    {
        $result = $this->simulated(self::sheetText(' ; accord : oui'), ['Référence' => 'FAC-42', 'Brouillon' => 'BR-007']);
        $tried = array_column($result['cases'], null, 'name');
        $draft = self::passage($tried['success'], 'Préparer un brouillon');

        self::assertSame(['app' => 'registre', 'action' => 'REGISTRE_CREATE_DRAFT'], $draft['tool']);
        self::assertSame([['name' => 'reference', 'value' => 'FAC-42'], ['name' => 'resultat', 'value' => 'Valide']], array_map(
            static fn (array $one): array => ['name' => $one['name'], 'value' => $one['value']],
            $draft['sends'],
        ));
        self::assertSame(
            [['Référence', 'FAC-42', 'Lire une pièce'], ['État', 'Valide', 'Examiner la pièce']],
            array_map(static fn (array $one): array => [$one['name'], $one['value'], $one['step']], $draft['reads']),
        );
        self::assertSame([['value' => 'BR-007', 'name' => 'Brouillon']], $draft['gives']);
        self::assertSame('Relire BR-007', $tried['success']['steps'][4]['label']);
        self::assertSame('Oui', self::french(self::passage($tried['success'], '{État}')['way'] ?? ''));
        // What a refused action would have sent is still shown.
        self::assertSame('no', self::passage($tried['refusal'], 'Préparer un brouillon')['end']);
        self::assertCount(2, self::passage($tried['refusal'], 'Préparer un brouillon')['sends']);
        // A reference that never came: the reason names the step and the field, and nothing would leave.
        $stopped = self::passage($tried['missing'], 'Préparer un brouillon');
        self::assertSame('failed', $stopped['state']);
        self::assertStringContainsString('Référence', $stopped['why']);
        self::assertStringContainsString('Lire une pièce', $stopped['why']);
        self::assertSame([], $stopped['sends']);
    }

    /** Nothing connected: the trial stops for real, and offers no other end to choose (28/12, seen on screen). */
    public function testAnActionThatCannotLeaveHasNoEndToChoose(): void
    {
        $this->connection->revoke();
        $text = "[Processus : Courriel]\n[Action : Écrire ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « A »]\n[Fin]";
        $result = $this->simulated($text);

        self::assertCount(1, $result['cases'], 'every case stops at the same place: one is shown');
        self::assertSame('blocked', $result['cases'][0]['state']);
        self::assertSame([], $result['cases'][0]['steps'][0]['ends']);
        self::assertStringContainsString('Registre', $result['cases'][0]['steps'][0]['why']);
        self::assertSame('End', $result['ways'][1]['to'] ?? $result['ways'][0]['to']);
    }

    public function testThePersonDecidesTheDataAndTheEnds(): void
    {
        $text = self::sheetText();
        $result = $this->simulated($text);
        $untried = array_values(array_filter($result['ways'], static fn (array $way): bool => !$way['followed']));
        // Two ways no case takes: the Agent failing, and the draft failing on its own.
        self::assertSame([['Examiner la pièce', 'failed']], array_map(
            static fn (array $way): array => [$way['label'], $way['end']],
            $untried,
        ));

        // Chosen: one more case, shown first; the others stay as they were.
        $chosen = $this->simulated($text, ends: [$untried[0]['node'] => 'failed']);
        self::assertSame(['chosen', ...array_column($result['cases'], 'name')], array_column($chosen['cases'], 'name'));
        self::assertSame([], array_filter($chosen['ways'], static fn (array $way): bool => !$way['followed']));
        $tried = $chosen['cases'][0];
        self::assertSame('failed', self::passage($tried, 'Examiner la pièce')['state']);
        self::assertSame('Reprendre le dossier', $tried['steps'][2]['label']);

        // An empty value is a missing one: the trial never makes it up.
        $tried = $this->trial($text, ['Référence' => '']);
        self::assertSame('failed', self::passage($tried, 'Préparer un brouillon')['state']);
        // What the person gives decides the way, as in a real run.
        $tried = $this->trial($text, ['État' => 'Anomalie']);
        self::assertSame('no', self::passage($tried, '{État}')['port']);
    }

    public function testASecondPassageDoesNotReuseTheFirstOnesValue(): void
    {
        $text = <<<'TEXT'
            [Processus : Relire deux fois]
            [Action #lire : Lire une pièce ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « Client » ; rend : Référence = piece.id]
            [Validation #choix : On relit ? ; qui : @lanceur ; si oui → #operation ; si non → #lire]
            [Action #operation : Préparer un brouillon ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « Lu »]
            [Fin #fin]
            TEXT;
        $tried = $this->trial($text, ['Référence' => ['FAC-1', '']], case: 'refusal');

        self::assertSame(['blocked', 1], [$tried['state'], count(array_filter(
            $tried['steps'],
            static fn (array $step): bool => $step['type'] === 'action' && $step['state'] === 'blocked',
        ))]);
        self::assertSame([1, 2], array_column(array_filter(
            $tried['steps'],
            static fn (array $step): bool => $step['label'] === 'Lire une pièce',
        ), 'turn'));
        self::assertSame([], $this->calls);
    }

    public function testALoopWithoutAnEndIsCut(): void
    {
        $text = <<<'TEXT'
            [Processus : Sans fin]
            [Tâche #faire : Faire ; qui : @lanceur]
            [Validation : C'est bon ? ; qui : @lanceur ; si oui → #fin ; si non → #faire]
            [Fin #fin]
            TEXT;
        $drawing = $this->drawn($text);
        $approval = array_values(array_filter($drawing['nodes'], static fn (array $node): bool => $node['type'] === 'approval'))[0]['id'];
        $tried = $this->simulation()->simulate($this->workspace, $this->owner, $drawing, [], [$approval => array_fill(0, 60, 'no')])['cases'][0];

        self::assertSame(ProcessSimulation::INTERRUPTED, $tried['state']);
    }

    public function testEachItemOfAListKeepsItsOwnValue(): void
    {
        $text = <<<'TEXT'
            [Processus : Factures ; au lancement, demander : pièces]
            [Pour chaque : {pièces} ; à la suite
              [Action : Lire {pièces} ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « {pièces} » ; rend : Référence = piece.id]
              [Action : Écrire ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « {pièces} »]
            ]
            [Tâche : Ranger ; qui : @lanceur]
            [Fin]
            TEXT;
        $tried = $this->trial($text, ['pièces' => 'A, B', 'Référence' => ['FAC-1', 'FAC-2']]);

        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => 'FAC-1']], ['piece' => ['id' => 'FAC-2']]];
        $this->launched($text, ['pièces' => 'A, B']);
        self::assertSame($this->sent('REGISTRE_CREATE_DRAFT'), $this->wouldSend($tried, 'REGISTRE_CREATE_DRAFT'));
        self::assertSame(['A', 'A', 'B', 'B'], array_values(array_filter(array_column($tried['steps'], 'item'))));
        self::assertSame(['done', 'Lire B'], [$tried['state'], $tried['steps'][2]['label']]);

        // Nothing left out of the list: the second item without its reference stops, the first one's never fills in.
        $tried = $this->trial($text, ['pièces' => 'A, B', 'Référence' => ['FAC-1', '']]);
        self::assertSame(['blocked', 'B'], [$tried['state'], $tried['steps'][3]['item']]);
    }

    public function testParallelBranchesMeetAgain(): void
    {
        $text = <<<'TEXT'
            [Processus : Recommandation]
            [En même temps : attendre toutes ; Production
              [Tâche : Préparer le plan média ; qui : @lanceur]
              [Tâche #visuels : Créer les visuels ; qui : @lanceur]
            ]
            [Validation : Les visuels ; qui : @lanceur ; si non → #visuels]
            [Fin]
            TEXT;
        $result = $this->simulated($text);
        $labels = array_column(array_column($result['cases'], null, 'name')['success']['steps'], 'label');

        self::assertSame(['Préparer le plan média', 'Créer les visuels', 'Production', 'Les visuels'], array_slice($labels, 0, 4));
        self::assertSame(['success', 'refusal'], array_column($result['cases'], 'name'));
        self::assertSame(['done', 'done'], array_column($result['cases'], 'state'));
        self::assertSame([], array_filter($result['ways'], static fn (array $way): bool => !$way['followed']));
    }

    public function testADelayIsReachedWithoutBeingWaitedFor(): void
    {
        $text = <<<'TEXT'
            [Processus : Recrutement]
            [Le premier qui arrive : Promesse ou relance
              [Attendre : un document ajouté] → #arrivee
              [Attendre : 7 jours] → #relance
            ]
            [Tâche #relance : Relancer la recrue ; qui : @lanceur ; → #arrivee]
            [Tâche #arrivee : Préparer l'arrivée ; qui : @lanceur]
            TEXT;
        $result = $this->simulated($text);
        $tried = array_column($result['cases'], null, 'name');

        self::assertSame(['success', 'silence'], array_keys($tried));
        self::assertNotContains('Relancer la recrue', array_column($tried['success']['steps'], 'label'));
        self::assertSame(7, self::passage($tried['silence'], 'Relancer la recrue')['day']);
        self::assertSame(0, ProcessClock::ahead());

        $client = <<<'TEXT'
            [Processus : Devis]
            [Avis du client : Le devis ; délai : 5 jours ; si pas de réponse : modifications demandées ; si oui → #fin ; si non → #revoir]
            [Tâche #revoir : Revoir le devis ; qui : @lanceur]
            [Fin #fin]
            TEXT;
        $tried = array_column($this->simulated($client)['cases'], null, 'name');
        self::assertSame(5, self::passage($tried['silence'], 'Revoir le devis')['day']);
    }

    /** @return array<string,array{0:array<string,mixed>,1?:array<string,mixed>,2?:list<string>}> */
    public static function everyKindOfStep(): array
    {
        $me = ['who' => ['type' => 'launcher'], 'due_days' => 0];

        return [
            'task' => [$me], 'approval' => [$me], 'client' => [$me], 'meeting' => [$me], 'document' => [$me],
            'present' => [$me], 'milestone' => [[]], 'folder' => [['name' => 'Dossier du client']],
            'notify' => [$me + ['message' => 'Prêt']],
            'wait' => [['days' => 3, 'hours' => 0]],
            'choice' => [$me + ['options' => ['A', 'B']], [], ['option-0', 'option-1']],
            'designate' => [$me + ['becomes' => 'relecteur', 'among' => [['type' => 'launcher']]]],
            'ask' => [$me + ['questions' => [['label' => 'Budget', 'type' => 'text']]]],
            'share' => [$me],
            'agent' => [['agent_id' => 'new:0', 'prompt' => 'Fais.']],
            'action' => [['tool' => ['app' => 'registre', 'action' => 'REGISTRE_GET_PIECE'], 'arguments' => ['dossier' => 'x']]],
            'if' => [['question' => 'Montant', 'op' => '>', 'value' => '1000'], ['ask' => [['label' => 'Montant', 'type' => 'text']]], ['yes', 'no']],
        ];
    }

    /** @dataProvider everyKindOfStep */
    public function testEveryKindOfStepIsTriedToItsEnd(array $config, array $more = [], array $ports = []): void
    {
        $type = $this->dataName();
        $ports = $ports ?: (in_array($type, ['approval', 'client'], true) ? ['yes', 'no'] : ['next']);
        $tried = $this->simulation()->simulate($this->workspace, $this->owner, $more + [
            'name' => 'Essai', 'nodes' => [
                ['id' => 's', 'type' => 'start'], ['id' => 'x', 'type' => $type, 'label' => 'Étape', 'config' => $config],
                ['id' => 'e', 'type' => 'end', 'label' => 'Fin'],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'x'],
                ...array_map(static fn (string $port): array => ['from' => 'x', 'to' => 'e', 'port' => $port], $ports),
            ],
        ]);

        $step = $tried['cases'][0]['steps'][0];
        self::assertSame(['done', $type, 'done'], [$tried['cases'][0]['state'], $step['type'], $step['state']], $tried['cases'][0]['why'] . $step['why'] . $step['reason']);
        self::assertSame($type === 'wait' ? 3 : 0, $step['day']);
        // What a trial cannot take is told: with these cases, every way is.
        self::assertSame([], $type === 'choice' || count($ports) < 2 ? [] : array_filter(
            $tried['ways'],
            static fn (array $way): bool => !$way['followed'],
        ));
    }

    /** The kinds tried here, and those tried by the tests below: none is left without a behaviour. */
    public function testNoKindOfStepIsForgotten(): void
    {
        $tried = [...array_keys(self::everyKindOfStep()), 'start', 'end', 'race', 'together', 'each', 'todo'];
        self::assertSame([], array_diff(ProcessTemplates::TYPES, $tried));

        $unbuilt = $this->drawn("[Processus : À finir]\n[À construire : Plus tard]\n[Tâche : Faire ; qui : @lanceur]");
        self::assertSame(ProcessSimulation::WAITING, $this->simulation()->simulate($this->workspace, $this->owner, $unbuilt)['cases'][0]['state']);
    }

    private static function french(string $word): string
    {
        return ['Yes' => 'Oui'][$word] ?? $word;
    }

    /** @return array<string,mixed> */
    private static function passage(array $tried, string $label): array
    {
        foreach ($tried['steps'] as $step) {
            if (str_starts_with($step['label'], $label) || ($label === '{État}' && $step['type'] === 'if')) {
                return $step;
            }
        }
        self::fail('No passage « ' . $label . ' ».');
    }

    /** @return list<array<string,mixed>> */
    private function wouldSend(array $tried, string $action): array
    {
        $sent = [];
        foreach ($tried['steps'] as $step) {
            if (($step['tool']['action'] ?? '') === $action && $step['state'] === 'done') {
                $sent[] = array_column($step['sends'], 'value', 'name');
            }
        }

        return $sent;
    }

    private function simulation(): ProcessSimulation
    {
        return new ProcessSimulation($this->agents, $this->actions, new DocumentTemplates(), $this->templates);
    }

    private function drawn(string $text): array
    {
        return $this->sheets->draft($this->workspace, $this->owner, ['text' => $text]);
    }

    private function simulated(string $text, array $values = [], array $ends = []): array
    {
        return $this->simulation()->simulate($this->workspace, $this->owner, $this->drawn($text), $values, $ends);
    }

    /** One case of the trial; the favourable one when this one takes the same path. */
    private function trial(string $text, array $values = [], array $ends = [], string $case = 'success'): array
    {
        $cases = array_column($this->simulated($text, $values, $ends)['cases'], null, 'name');

        return $cases[$case] ?? $cases['success'];
    }

    /** @return array<string,int> what the real store holds, by kind */
    private function rows(): array
    {
        $rows = [];
        foreach (['process', 'process_run', 'mission', 'operation', 'trigger', 'trigger_event', 'process_action_call'] as $kind) {
            $rows[$kind] = count($this->store->list($kind, (string) $this->workspace->getId(), null, 200));
        }

        return $rows;
    }
}
