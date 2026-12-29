<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Composio\Domain\Entities\ComposioConnectionEntity;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessValues;
use Presentation\Validation\ValidationException;
use Psr\Http\Client\ClientExceptionInterface;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Tests\Support\ConnectedFlow;

/**
 * Plan « 4 correctifs », lot A (28/12): an action never leaves with a value missing or out of date, on the real
 * engine and a fictitious application.
 */
final class ProcessActionValuesTest extends TestCase
{
    use ConnectedFlow;

    private const DRAFT = 'REGISTRE_CREATE_DRAFT';

    protected function setUp(): void
    {
        $this->boot();
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function nothingUseful(): iterable
    {
        foreach (['registre', 'registre-mcp'] as $app) {
            yield $app . ': the field is absent' => [['piece' => ['titre' => 'x']], $app];
            yield $app . ': the field is null' => [['piece' => ['id' => null]], $app];
            yield $app . ': the field is empty' => [['piece' => ['id' => '']], $app];
        }
    }

    /**
     * @dataProvider nothingUseful
     * @param array<string,mixed> $read
     */
    public function testAReferenceTheReadingDidNotGiveStopsTheActionBeforeItIsSent(array $read, string $app): void
    {
        $this->connectMcp();
        $this->says['REGISTRE_GET_PIECE'] = [$read];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(str_replace('outil : registre /', 'outil : ' . $app . ' /', self::sheetText()));

        self::assertCount(1, $this->calls, 'one reading, no writing');
        self::assertSame('active', self::stepOf($run, 'Reprendre le dossier')['status']);
        self::assertNull(self::stepOf($run, 'Relire'));
        $step = self::stepOf($run, 'Préparer un brouillon');
        self::assertSame('failed', $step['port']);
        self::assertStringContainsString('Référence', $step['reason_detail']);
        self::assertStringContainsString('Lire une pièce', $step['reason_detail']);
    }

    /**
     * @dataProvider nothingUseful
     * @param array<string,mixed> $read
     */
    public function testNoApprovalIsAskedForAnActionThatCannotLeave(array $read, string $app): void
    {
        $this->connectMcp();
        $this->says['REGISTRE_GET_PIECE'] = [$read];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(str_replace('outil : registre /', 'outil : ' . $app . ' /', self::sheetText(' ; accord : oui')));

        self::assertCount(1, $this->calls);
        self::assertSame('failed', self::stepOf($run, 'Préparer un brouillon')['port']);
        $titles = array_map(static fn ($task): string => $task->getTitle(), array_values($this->tasks));
        self::assertSame(['Reprendre le dossier'], $titles);
    }

    /** @return iterable<string, array{array<string,mixed>, mixed, mixed}> the field, what is read, what is sent */
    public static function exactValues(): iterable
    {
        yield 'a text' => [['type' => 'string'], 'FAC-42', 'FAC-42'];
        yield 'zero' => [['type' => 'integer'], 0, 0];
        yield 'a decimal' => [['type' => 'number'], 12.5, 12.5];
        yield 'an amount as written here' => [['type' => 'number'], '1 250,50', 1250.5];
        yield 'a no' => [['type' => 'boolean'], false, false];
        yield 'a yes' => [['type' => 'boolean'], true, true];
        yield 'an object' => [['type' => 'object'], ['a' => 1, 'b' => ['c' => 'd']], ['a' => 1, 'b' => ['c' => 'd']]];
        yield 'a list' => [['type' => 'array', 'items' => ['type' => 'integer']], [3, 4], [3, 4]];
        yield 'a text that holds braces' => [['type' => 'string'], 'Voir {État} et {Inconnu}', 'Voir {État} et {Inconnu}'];
        yield 'one of set choices' => [['type' => 'string', 'enum' => ['A', 'B']], 'B', 'B'];
    }

    /** @dataProvider exactValues */
    public function testAValueReachesTheApplicationAsItsFieldWantsIt(array $field, mixed $read, mixed $sent): void
    {
        $this->schema[self::DRAFT]['properties']['reference'] = $field;
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => $read]]];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(self::sheetText());

        self::assertSame([['reference' => $sent, 'resultat' => 'Valide']], $this->sent(self::DRAFT));
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
    }

    /** @return iterable<string, array{array<string,mixed>, mixed}> */
    public static function unreadable(): iterable
    {
        yield 'a word for a number' => [['type' => 'integer'], 'bientôt'];
        yield 'a decimal for a whole number' => [['type' => 'integer'], 12.5];
        yield 'a word for a yes / no' => [['type' => 'boolean'], 'peut-être'];
        yield 'a word for an object' => [['type' => 'object'], 'FAC-42'];
        yield 'a word out of the choices' => [['type' => 'string', 'enum' => ['A', 'B']], 'C'];
        yield 'a word in a list of numbers' => [['type' => 'array', 'items' => ['type' => 'integer']], '3, quatre'];
    }

    /** @dataProvider unreadable */
    public function testAValueItsFieldCannotReadIsRefusedAndNotGuessed(array $field, mixed $read): void
    {
        $this->schema[self::DRAFT]['properties']['reference'] = $field;
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => $read]]];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(self::sheetText());

        self::assertSame([], $this->sent(self::DRAFT));
        $step = self::stepOf($run, 'Préparer un brouillon');
        self::assertSame('type', $step['stop']['kind']);
        self::assertSame('Lire une pièce', $step['stop']['step']);
        self::assertStringNotContainsString((string) json_encode($read), $step['reason_detail']);
    }

    public function testATextWrittenForTheApplicationIsSentAsItIs(): void
    {
        $this->schema[self::DRAFT]['properties'] += ['corps' => ['type' => 'object'], 'gabarit' => ['type' => 'string'], 'vide' => ['type' => 'string']];
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => 'L"été" {1}']]];
        $this->hands = [['État' => 'Valide']];

        $this->launched(str_replace('resultat = « {État} »', 'resultat = « {État} » | corps = « {"ref": "{Référence}", "n": {"a": 1}} » | gabarit = « Bonjour {{prenom}}, N° {Référence} » | vide = «  »', self::sheetText()));

        self::assertSame([[
            'reference' => 'L"été" {1}', 'resultat' => 'Valide',
            'corps' => ['ref' => 'L"été" {1}', 'n' => ['a' => 1]],
            'gabarit' => 'Bonjour {{prenom}}, N° L"été" {1}',
        ]], $this->sent(self::DRAFT));
    }

    public function testAFieldNamingWhatNoStepGivesIsRefusedWhenTheProcessIsSaved(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Refference');

        $this->published(str_replace('reference = « {Référence} »', 'reference = « {Refference} »', self::sheetText()));
    }

    /** Saved before the 28/12: still readable, and stopped when it runs. */
    public function testAnOldProcessNamingWhatNoStepGivesStopsWhenItRuns(): void
    {
        $process = $this->published(self::sheetText());
        $row = $this->store->get($process['id']);
        foreach ($row['payload']['nodes'] as $index => $node) {
            if ($node['label'] === 'Préparer un brouillon') {
                $row['payload']['nodes'][$index]['config']['arguments']['reference'] = '{Refference}';
            }
        }
        $this->store->save($row);
        $this->hands = [['État' => 'Valide']];

        $run = $this->runs->launch($process['id'], $this->folder, $this->owner);

        self::assertSame([], $this->sent(self::DRAFT));
        self::assertSame(
            ['kind' => 'unknown', 'field' => 'reference', 'name' => 'Refference'],
            array_slice(self::stepOf($run, 'Préparer un brouillon')['stop'], 0, 3),
        );
    }

    /** No « si échec »: the step stops, says why, and goes on once the value is there. */
    private function blocked(): array
    {
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => []], ['piece' => ['id' => 'FAC-42']]];
        $this->hands = [['État' => 'Valide'], ['État' => 'Valide']];
        $run = $this->launched(str_replace('rend : Brouillon = id ; si échec → #reprise', 'rend : Brouillon = id', self::sheetText()));
        self::assertSame('blocked', $run['status']);
        self::assertSame([], $this->sent(self::DRAFT));

        return $run;
    }

    public function testAStoppedActionGoesBackToTheStepThatGivesItsValue(): void
    {
        $run = $this->blocked();
        $node = self::nodeOf($run, 'Préparer un brouillon');
        $stop = $this->runs->view($run)['steps']->{$node}['stop'];
        self::assertSame(['Lire une pièce', 'Examiner la pièce'], $stop['redo']);

        $run = $this->runs->resumeFrom($run, $node, $this->owner);

        self::assertSame([['reference' => 'FAC-42', 'resultat' => 'Valide']], $this->sent(self::DRAFT));
        self::assertSame('active', $run['status']);
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
        $titles = array_map(static fn ($task): string => $task->getTitle(), array_values($this->tasks));
        self::assertContains('Relire BR-007', $titles);
    }

    public function testAPersonGivesTheMissingValueOfAStoppedAction(): void
    {
        $run = $this->blocked();

        $run = $this->runs->giveValue($run, self::nodeOf($run, 'Préparer un brouillon'), $this->owner, 'FAC-77');

        self::assertSame([['reference' => 'FAC-77', 'resultat' => 'Valide']], $this->sent(self::DRAFT));
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
        self::assertContains('given', array_column($run['payload']['history'], 'port'));
    }

    /** @return iterable<string, array{string,bool|null,int}> */
    public static function decisions(): iterable
    {
        yield 'refused' => [' ; accord : oui', false, 0];
        yield 'approved' => [' ; accord : oui', true, 1];
        yield 'not asked' => ['', null, 1];
    }

    /** @dataProvider decisions */
    public function testAnActionLeavesOnceItIsAllowed(string $settings, ?bool $yes, int $sent): void
    {
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(self::sheetText($settings));
        if ($yes !== null) {
            self::assertSame([], $this->sent(self::DRAFT));
            $run = $this->decided($run, 'Préparer un brouillon', $yes);
        }

        self::assertCount($sent, $this->sent(self::DRAFT));
        self::assertSame($sent === 1 ? 'active' : null, self::stepOf($run, 'Relire')['status'] ?? null);
    }

    public function testAnotherValueThanTheOneApprovedAsksAgain(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        foreach ($run['payload']['answers'] as $index => $answer) {
            if ($answer['label'] === 'Référence') {
                $run['payload']['answers'][$index]['value'] = 'FAC-43';
            }
        }

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertSame([], $this->sent(self::DRAFT), 'the yes given was for another content');
        self::assertSame('active', self::stepOf($run, 'Préparer un brouillon')['status']);
        $asked = end($this->tasks);
        self::assertStringContainsString('FAC-43', (string) $asked->getDescription());
        self::assertContains('reference : FAC-43', self::stepOf($run, 'Préparer un brouillon')['details'], 'said under the conversation too');

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertSame([['reference' => 'FAC-43', 'resultat' => 'Valide']], $this->sent(self::DRAFT));
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
    }

    /** A run that waited for its yes before the update (28/12) holds none of what is kept since: it goes on, once. */
    public function testAYesAskedForBeforeTheUpdateStillSendsOnce(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $nodeId = self::nodeOf($run, 'Préparer un brouillon');
        unset($run['payload']['steps'][$nodeId]['approved']);
        $run['payload']['answers'] = array_map(
            static fn (array $answer): array => array_intersect_key(
                $answer,
                ['label' => 1, 'type' => 1, 'options' => 1, 'value' => 1],
            ),
            $run['payload']['answers'],
        );

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertSame([['reference' => 'FAC-42', 'resultat' => 'Valide']], $this->sent(self::DRAFT));
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
    }

    public function testAnApplicationWhoseAccountNoLongerOpensIsToBeSignedInAgain(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $this->connection->fail();

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertStringContainsString('must be signed in again', (string) self::stepOf($run, 'Préparer un brouillon')['reason']);
    }

    public function testAnotherAccountThanTheOneApprovedAsksAgain(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $this->connection->activate('autre_compte');

        $run = $this->decided($run, 'Préparer un brouillon', true);
        self::assertSame([], $this->sent(self::DRAFT));

        $this->decided($run, 'Préparer un brouillon', true);
        self::assertSame('autre_compte', end($this->calls)['account']);
        self::assertCount(1, $this->sent(self::DRAFT));
    }

    public function testARightWithdrawnAfterTheYesStopsTheAction(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $this->connection->setPermission(self::DRAFT, ComposioConnectionEntity::NEVER, false);

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertSame([], $this->sent(self::DRAFT));
        self::assertSame('failed', self::stepOf($run, 'Préparer un brouillon')['port']);
    }

    /** The same reading, done again, gives nothing: what it gave the time before is not sent. */
    public function testAnEarlierValueIsNotSentOnceItsStepWorkedAgainWithoutGivingIt(): void
    {
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => 'FAC-1']], ['piece' => []]];
        $text = <<<'TEXT'
            [Processus : Relire en boucle ; au lancement, demander : Client]
            [Action #lire : Lire une pièce ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « {Client} » ; rend : Référence = piece.id]
            [Action #operation : Préparer un brouillon ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « {Client} »]
            [Validation : Une autre pièce ? ; qui : @lanceur ; si oui → #lire ; si non → #fin]
            [Fin #fin]
            TEXT;
        $run = $this->launched($text, ['Client' => 'ACME']);
        self::assertSame([['reference' => 'FAC-1', 'resultat' => 'ACME']], $this->sent(self::DRAFT));

        $run = $this->decided($run, 'Une autre pièce', true);

        self::assertCount(1, $this->sent(self::DRAFT), 'nothing more was sent');
        self::assertSame('missing', self::stepOf($run, 'Préparer un brouillon')['stop']['kind']);
        $client = array_values(array_filter($run['payload']['answers'], static fn (array $one): bool => $one['label'] === 'Client'))[0];
        self::assertArrayNotHasKey('stale', $client, 'what was said at launch still counts');
    }

    /** Seen live on 29/12: a search that finds nothing asked « Le fichier trouvé est « {Nom} » ». */
    public function testAQuestionSaysThatNothingWasFoundRatherThanTheNameOfTheValue(): void
    {
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => []]];
        $text = <<<'TEXT'
            [Processus : Chercher ; au lancement, demander : Client]
            [Action #lire : Chercher ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « {Client} » ; rend : Référence = piece.id, Client = piece.client]
            [Validation : Est-ce {Référence} pour {Client} ? ; qui : @lanceur ; si oui → #operation ; si non → #fin]
            [Action #operation : Préparer un brouillon ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « {Client} »]
            [Fin #fin]
            TEXT;
        $run = $this->launched($text, ['Client' => 'ACME']);

        $titles = array_map(static fn ($task): string => $task->getTitle(), array_values($this->tasks));
        self::assertStringContainsString('Est-ce (nothing found) pour ACME ?', implode("\n", $titles));

        $run = $this->decided($run, 'Est-ce', true);
        $stop = self::stepOf($run, 'Préparer un brouillon')['stop'];
        self::assertSame(['missing', 'Référence', self::nodeOf($run, 'Chercher')], [$stop['kind'], $stop['name'], $stop['from']]);
        self::assertSame([], $this->sent(self::DRAFT));
    }

    /** Each item of a « For each » reads its own results, in turn or all at once. */
    public function testTheItemsOfAForEachNeverMixTheirValues(): void
    {
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => 'FAC-A']], ['piece' => []], ['piece' => ['id' => 'FAC-C']]];
        $text = <<<'TEXT'
            [Processus : Par client ; au lancement, demander : Clients]
            [Pour chaque : {Clients}
              [Action #lire : Lire {Clients} ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « {Clients} » ; rend : Référence = piece.id]
              [Validation : Envoyer {Clients} ; qui : @lanceur ; si oui → #operation ; si non → #rien]
              [Action #operation : Brouillon {Clients} ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « {Clients} »]
              [Jalon #rien : Vu {Clients}]
            ]
            [Fin #fin]
            TEXT;
        $run = $this->launched($text, ['Clients' => 'A, B {Référence}, C']);
        self::assertSame(['A', 'B {Référence}', 'C'], array_column($this->sent('REGISTRE_GET_PIECE'), 'dossier'));

        $run = $this->decided($run, 'Envoyer A', true);
        $run = $this->decided($run, 'Envoyer B', true);

        self::assertSame([['reference' => 'FAC-A', 'resultat' => 'A']], $this->sent(self::DRAFT));
        self::assertSame('missing', self::stepOf($run, 'Brouillon B')['stop']['kind']);
    }

    public function testALongValueIsSentWholeOrNotAtAll(): void
    {
        $long = str_repeat('é', ProcessValues::SHOWN + 100);
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => $long]], ['piece' => ['id' => str_repeat('é', ProcessValues::WHOLE + 1)]]];
        $this->hands = [['État' => 'Valide'], ['État' => 'Valide']];

        $run = $this->launched(self::sheetText());
        self::assertSame($long, $this->sent(self::DRAFT)[0]['reference']);
        self::assertSame(ProcessValues::SHOWN, mb_strlen($run['payload']['answers'][0]['value']));

        $run = $this->launched(self::sheetText());
        self::assertCount(1, $this->sent(self::DRAFT));
        self::assertSame('cut', self::stepOf($run, 'Préparer un brouillon')['stop']['kind']);
    }

    /** An answer too big to be kept whole still gives the values asked of it. */
    public function testADeepValueOfABigAnswerIsStillRead(): void
    {
        $this->says['REGISTRE_GET_PIECE'] = [['piece' => ['id' => 'FAC-42', 'texte' => str_repeat('x', 40000)]]];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(self::sheetText());

        self::assertSame('FAC-42', $this->sent(self::DRAFT)[0]['reference']);
        self::assertLessThan(5000, strlen((string) json_encode(self::stepOf($run, 'Lire une pièce'))));
    }

    /** @return iterable<string, array{string}> */
    public static function families(): iterable
    {
        yield 'Composio' => ['registre'];
        yield 'MCP' => ['registre-mcp'];
    }

    /**
     * No answer: the draft may exist. Nobody sends it again on their own, not even the « si échec » way.
     *
     * @dataProvider families
     */
    public function testACallLeftWithoutAnswerWaitsForAPerson(string $app): void
    {
        $this->connectMcp();
        $lost = new class ('timeout') extends OutboundRequestException implements ClientExceptionInterface {
        };
        $this->says[self::DRAFT] = [$lost, ['id' => 'BR-008']];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(str_replace('outil : registre /', 'outil : ' . $app . ' /', self::sheetText()));

        self::assertSame('blocked', $run['status']);
        self::assertNull(self::stepOf($run, 'Reprendre le dossier'));
        self::assertSame('uncertain', self::stepOf($run, 'Préparer un brouillon')['stop']['kind']);
        self::assertCount(1, $this->sent(self::DRAFT));

        $run = $this->runs->unblock($run, self::nodeOf($run, 'Préparer un brouillon'), $this->owner, true);

        self::assertCount(2, $this->sent(self::DRAFT), 'a person asked for it');
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
    }

    /** A refusal of the application is no doubt: « si échec » goes on as drawn. */
    public function testARefusalOfTheApplicationTakesTheWayPlanned(): void
    {
        $this->says[self::DRAFT] = [['successful' => false, 'error' => 'Period closed']];
        $this->hands = [['État' => 'Valide']];

        $run = $this->launched(self::sheetText());

        self::assertSame('active', self::stepOf($run, 'Reprendre le dossier')['status']);
        self::assertStringContainsString('Period closed', self::stepOf($run, 'Préparer un brouillon')['reason_detail']);
    }

    /** The server stopped after the call and before the run was kept: the answer noted is used, nothing is sent twice. */
    public function testARunTakenUpAfterACutDoesNotSendTwice(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $before = $this->store->get($run['id']);

        $this->decided($run, 'Préparer un brouillon', true);
        self::assertCount(1, $this->sent(self::DRAFT));
        $lost = $this->store->get($run['id']);
        $this->store->save(['payload' => $before['payload'], 'status' => $before['status']] + $lost);
        $run = $this->runs->advance($this->store->get($run['id']));

        self::assertCount(1, $this->sent(self::DRAFT));
        self::assertSame('active', self::stepOf($run, 'Relire')['status']);
    }

    /** Cut in the middle of the call: noted as sent, never as answered. */
    public function testARunTakenUpInTheMiddleOfACallAsksAPerson(): void
    {
        $this->hands = [['État' => 'Valide']];
        $run = $this->launched(self::sheetText(' ; accord : oui'));
        $node = self::nodeOf($run, 'Préparer un brouillon');
        $this->store->create('process_action', (string) $this->workspace->getId(), (string) $this->owner->getId(), 'process-action:' . $run['id'] . ':' . $node . ':1', ['token' => 'other'], $run['id']);

        $run = $this->decided($run, 'Préparer un brouillon', true);

        self::assertSame([], $this->sent(self::DRAFT));
        self::assertSame('uncertain', self::stepOf($run, 'Préparer un brouillon')['stop']['kind']);
    }

    public function testAQuestionLeftEmptyAtLaunchIsLeftOutUnlessTheFieldIsRequired(): void
    {
        $text = <<<'TEXT'
            [Processus : Brouillon ; au lancement, demander : Référence, Remarque]
            [Action : Préparer un brouillon ; outil : registre / REGISTRE_CREATE_DRAFT ; avec : reference = « {Référence} » | resultat = « x » | note = « {Remarque} »]
            [Fin #fin]
            TEXT;
        $process = $this->published($text);

        $this->runs->launch($process['id'], $this->folder, $this->owner, answers: ['Référence' => 'R1'], alone: true);
        self::assertSame([['reference' => 'R1', 'resultat' => 'x']], $this->sent(self::DRAFT));

        $run = $this->runs->launch($process['id'], $this->folder, $this->owner, answers: ['Remarque' => 'n'], alone: true);
        self::assertCount(1, $this->sent(self::DRAFT));
        self::assertSame(['required', 'Référence'], [self::stepOf($run, 'Préparer')['stop']['kind'], self::stepOf($run, 'Préparer')['stop']['name']]);

        $this->runs->giveValue($run, self::nodeOf($run, 'Préparer'), $this->owner, 'R2');
        self::assertSame('R2', $this->sent(self::DRAFT)[1]['reference']);
    }
}
