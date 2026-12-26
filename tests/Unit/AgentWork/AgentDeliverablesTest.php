<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{DeliverableEdits, MissionTools};
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\{AbstractLibraryItemEntity, ArtifactEntity, DocumentEntity};
use Ai\Domain\ValueObjects\Content;
use PHPUnit\Framework\TestCase;
use Tests\Support\AgentBench;
use Tests\Support\Fixtures;

/** What an Agent hands over: one document, corrected where it is, whose former versions stay. */
final class AgentDeliverablesTest extends TestCase
{
    use AgentBench;

    private const LETTER = "# Lettre\n\nBonjour Paul,\n\nMerci.\n";

    protected function setUp(): void
    {
        $this->openBench();
        $terminal = MissionStore::fingerprint([Provider::ANTHROPIC, $this->profile()['native_tools'][0]]);
        $this->agentId = $this->newAgent('Bureau', 'Fait les documents.', ['resources' => ['native_tool:' . $terminal]]);
    }

    public function testAWordFileIsHandedOverThenCorrectedInTheSameDocument(): void
    {
        $name = 'Facture d’août (Marc).docx';
        $first = $this->handsOver('Fais la facture de Marc.', ['filename' => $name], 'PK facture à 100 000');
        self::assertSame(['deposited' => $name, 'version' => 1], array_slice($this->answered(), 0, 2));
        $document = $this->onlyDocument();
        self::assertSame('PK facture à 100 000', $this->bytesOf($document));
        self::assertSame($name, $document->getTitle()->value, 'the name as it was written');

        // 24/12, first real trial: a name with a space was not recognised, and a second document was made.
        $second = $this->handsOver('Passe-la à 120 000.', ['filename' => $name], 'PK facture à 120 000');
        self::assertSame(2, $this->answered()['version']);
        self::assertSame($document, $this->onlyDocument(), 'one document, not two');
        self::assertSame('PK facture à 120 000', $this->bytesOf($document));
        self::assertSame(
            ['PK facture à 100 000'],
            array_map(fn ($file): string => $this->stored[$file->getObjectKey()->value], array_values($document->getFormerFiles())),
            'the invoice as it was before stays in its history',
        );
        // The end of the turn collects the output folder: what the action handed over is not handed over twice.
        self::assertCount(1, $this->rows($first));
        self::assertCount(1, $this->rows($second));
    }

    /** 25/12: in three real trials the Agent said it could not open a file of the Library. */
    public function testAnAgentOpensAFileOfTheLibraryByItself(): void
    {
        $invoice = $this->newDocument('Facture du 12.docx', '');
        $invoice->attachFile($this->newFile('facture-12.docx', 'PK facture du 12'));
        // Of another workspace: not theirs to open.
        $salaries = $this->newDocument('Salaires', 'Paul : 200 000');
        (new \ReflectionProperty(AbstractLibraryItemEntity::class, 'workspace'))->setValue($salaries, Fixtures::userAndWorkspace()[1]);
        $mission = $this->speaks($this->give('Compare avec la facture du 12.'));

        $this->claude->call([
            [MissionTools::OPEN, ['id' => (string) $invoice->getId()]],
            [MissionTools::OPEN, ['id' => (string) $salaries->getId()]],
        ]);
        $mission = $this->pass($mission);
        [$opened, $refused] = $this->claude->sent('user.custom_tool_result');
        $place = json_decode($opened['content'][0]['text'], true)['file'];
        self::assertStringStartsWith('/mnt/session/uploads/Facture_du_12-', $place);
        $mounted = array_column($this->claude->current()['resources'], 'file_id', 'mount_path');
        self::assertSame('PK facture du 12', $this->claude->files[$mounted[$place]]['bytes'], 'there when it hears so');
        self::assertTrue($refused['is_error'], 'What the person cannot open stays closed.');
        self::assertCount(1, $mounted);
        // It is one of the work's documents: a later message, or a new session, finds it again.
        self::assertContains((string) $invoice->getId(), array_column($mission['payload']['sources'], 'id'));

        $this->claude->call([[MissionTools::OPEN, ['id' => (string) $invoice->getId()]]]);
        $mission = $this->pass($mission);
        self::assertSame($place, $this->answered()['file']);
        self::assertCount(1, $this->claude->current()['resources'], 'Opened again, it is not sent twice.');
        $this->claude->reply('Les deux factures sont identiques.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        $steps = array_column($this->store->list('item', $mission['workspace_id'], $mission['id']), 'payload');
        self::assertContains('Ouvrir « Facture du 12.docx »', array_column(array_column($steps, 'item'), 'label'));
    }

    /** 25/12: its card shows its first words, and the Chat that goes on about it knows them. */
    public function testAWordFileKeepsItsFirstWords(): void
    {
        $word = new \PhpOffice\PhpWord\PhpWord();
        $page = $word->addSection();
        $page->addText('Facture de Marc');
        $page->addText('Total : 1 900 F CFA');
        ob_start();
        \PhpOffice\PhpWord\IOFactory::createWriter($word)->save('php://output');
        $mission = $this->handsOver('Fais la facture.', ['filename' => 'Facture.docx'], (string) ob_get_clean());

        $words = $this->rows($mission)[0]['payload']['excerpt'];
        self::assertStringContainsString('Facture de Marc', $words);
        self::assertStringContainsString('Total : 1 900 F CFA', $words);
        self::assertNotNull($this->onlyDocument()->getSourceFile(), 'It stays a file, not a text to edit.');
    }

    /** 25/12: someone who did not write them reads its documents before they are its last word. */
    public function testWhatAReviewFindsGoesBackToTheAgentOnce(): void
    {
        $read = [];
        $this->proofreads = static function (string $answer, array $documents) use (&$read): array {
            $read[] = [$answer, $documents];

            return ['errors' => ['Le total est de 1 900 F CFA, pas de 2 900.'], 'credits' => 2.0];
        };
        $mission = $this->speaks($this->give('Fais la facture.'));
        $this->claude->call([
            [MissionTools::DELIVERABLE, ['filename' => 'facture.md', 'content' => 'Total : 2 900 F CFA']],
        ]);
        $mission = $this->pass($mission);
        $this->claude->reply('Total : 2 900 F CFA.');
        $mission = $this->passUntil(fn (): bool => $this->claude->current()['status'] === 'running', $mission);
        self::assertSame([['Total : 2 900 F CFA.', ['facture.md' => 'Total : 2 900 F CFA']]], $read);
        $told = $this->claude->sent('user.message');
        self::assertStringContainsString('- Le total est de 1 900 F CFA, pas de 2 900.', end($told)['content'][0]['text']);

        $this->claude->call([[MissionTools::DELIVERABLE, ['filename' => 'facture.md', 'edits' => [
            ['old_string' => '2 900', 'new_string' => '1 900'],
        ]]]]);
        $mission = $this->pass($mission);
        $this->claude->reply('Total : 1 900 F CFA.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertCount(1, $read, 'once: it is a review, not a loop');
        self::assertSame('Total : 1 900 F CFA', $this->onlyDocument()->getContent()->value);
        $answers = array_filter($this->library, static fn (object $item): bool => $item->getMeta('agent_answer') === true);
        self::assertSame(['Total : 1 900 F CFA.'], array_values(array_map(
            static fn (object $item): string => $item->getContent()->value,
            $answers,
        )), 'one answer is kept, the corrected one');
        self::assertSame(2.0, (float) $mission['payload']['review_credits']);
    }

    /** A text written straight into Portia escaped the review: it had no file (real trial of 25/12). */
    public function testATextWrittenInPortiaIsReviewedAsItStandsNow(): void
    {
        $read = null;
        $this->proofreads = static function (string $answer, array $documents) use (&$read): array {
            $read = $documents;

            return ['errors' => [], 'credits' => 1.0];
        };
        $mission = $this->speaks($this->give('Écris la page d’accueil.'));
        $asIs = ['title' => 'Accueil', 'content' => 'Ouvert de 6 h à 20 h'];
        $wrote = function (string $method, string $path, array $answer, array $more = []) use ($mission): void {
            $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], uniqid('op', true), [
                'name' => 'write_in_portia', 'arguments' => ['method' => $method, 'path' => $path],
                'result' => ['output' => json_encode(['status' => 200, 'answer' => $answer]), 'credits' => 0],
            ] + $more, $mission['id'], status: 'done');
        };
        $wrote('POST', '/api/editor/documents', ['content' => 'Ouvert de 6 h'] + $asIs);
        $wrote('PATCH', '/api/editor/documents/01a2ad44-98fa-712d-90b3-ffdb7b01a2e0', $asIs);
        $wrote('GET', '/api/editor/documents/lu', ['title' => 'Lu', 'content' => 'Seulement lu'], ['read_only' => true]);
        $wrote('POST', '/api/work-folders', ['title' => 'Projet', 'content' => 'Pas un texte']);
        $this->claude->reply('La page est écrite.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);

        self::assertSame(['Accueil' => 'Ouvert de 6 h à 20 h'], $read);
    }

    public function testAnAgentCorrectsTheTextAsThePersonLeftIt(): void
    {
        $this->handsOver('Écris la lettre.', ['filename' => 'lettre.md', 'content' => self::LETTER]);
        $document = $this->onlyDocument();
        $shown = $this->shownInTheChat();
        self::assertNull($document->getSourceFile(), 'a text, whatever file it was handed over with');

        // The person corrects the name in the editor.
        $theirs = str_replace('Paul', 'Pauline', self::LETTER);
        $document->setContent(new Content($theirs))->setEditorValue(['blocks' => []]);
        $this->handsOver('Remplace merci par à bientôt.', ['filename' => 'lettre.md', 'edits' => [
            ['old_string' => 'Merci.', 'new_string' => 'À bientôt.'],
        ]]);

        $now = "# Lettre\n\nBonjour Pauline,\n\nÀ bientôt.\n";
        self::assertSame([$document, $now], [$this->onlyDocument(), $document->getContent()->value]);
        self::assertSame($now, $shown->getContent()->value, 'the chat shows the same');
        self::assertSame(
            [self::LETTER, $theirs, $now],
            array_map(fn ($version): string => $version->getContent()->value, iterator_to_array($shown->getVersions(), false)),
        );
        self::assertSame([self::LETTER, $theirs, $now], $this->history($document));
        // The work read the letter the person had corrected, not the one first handed over.
        $given = array_filter($this->claude->files, static fn (array $file): bool => $file['bytes'] === $theirs);
        self::assertNotSame([], $given);
        self::assertStringEndsWith('.md', current($given)['filename']);
    }

    public function testATextCorrectedInTheChatIsCorrectedInTheLibrary(): void
    {
        $this->handsOver('Écris la lettre.', ['filename' => 'lettre.md', 'content' => self::LETTER]);
        $document = $this->onlyDocument();
        $theirs = str_replace('Paul', 'Pauline', self::LETTER);
        $edits = new DeliverableEdits($this->store, $this->artifacts);

        // Shared with the conversation only: a colleague's change stays in the chat.
        $shown = $this->shownInTheChat()->setContent(new Content($theirs));
        $edits->record($shown, $this->newColleague('Zoe'));
        self::assertSame(self::LETTER, $document->getContent()->value);

        $edits->record($shown, $this->person);
        self::assertSame($theirs, $document->getContent()->value);
        self::assertSame([self::LETTER, $theirs], $this->history($document));
        self::assertNull($document->getEditorValue(), 'the editor opens on this text');
    }

    public function testACorrectionThatDoesNotFitComesBackWithTheTextAsItIs(): void
    {
        $this->handsOver('Écris la lettre.', ['filename' => 'lettre.md', 'content' => self::LETTER]);
        $mission = $this->speaks($this->give('Remplace cordialement par à bientôt.'));
        $this->claude->call([[MissionTools::DELIVERABLE, ['filename' => 'lettre.md', 'edits' => [
            ['old_string' => 'Cordialement', 'new_string' => 'À bientôt'],
        ]]]]);
        $mission = $this->pass($mission);
        $refusal = $this->claude->sent('user.custom_tool_result')[1]['content'][0]['text'];
        self::assertStringContainsString('Bonjour Paul', $refusal, 'it reads the text and tries again');
        self::assertSame(self::LETTER, $this->onlyDocument()->getContent()->value);
        self::assertSame([], $this->rows($mission));
        $this->claude->reply('Il n’y a pas « cordialement » dans la lettre.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testWhatWasHandedOverIsNotReplacedByItsDraft(): void
    {
        $mission = $this->pass($this->give('Écris la lettre.'));
        $this->claude->save('lettre.md', "# Brouillon\n");
        $this->claude->save('annexe.md', "# Annexe\n");
        $this->claude->call([[MissionTools::DELIVERABLE, ['filename' => 'lettre.md', 'content' => self::LETTER]]]);
        $mission = $this->pass($mission);
        // Handed over again as it is: the same version.
        $this->claude->call([[MissionTools::DELIVERABLE, ['filename' => 'lettre.md', 'content' => self::LETTER]]]);
        $mission = $this->pass($mission);
        $this->claude->reply('Voici la lettre.');
        $mission = $this->close($mission);

        $given = array_map(static fn (array $row): array => [
            $row['payload']['path'], $row['payload']['version'], $row['payload']['excerpt'],
        ], $this->rows($mission));
        self::assertEqualsCanonicalizing([
            ['lettre.md', 1, self::LETTER],
            // What it forgot to hand over is not lost.
            ['annexe.md', 1, "# Annexe\n"],
        ], $given);
    }

    /** Handing over twice is handing over once: nobody has to be asked. */
    public function testAHandOverTheServerStoppedInTheMiddleOfStartsAgainByItself(): void
    {
        $mission = $this->pass($this->give('Fais la facture de Marc.'));
        $this->claude->save('facture.docx', 'PK facture');
        $this->stopDuring(MissionTools::DELIVERABLE);
        $this->claude->call([[MissionTools::DELIVERABLE, ['filename' => 'facture.docx']]]);
        $mission = $this->pass($mission, 2);
        self::assertCount(2, $this->carriedOut);
        self::assertSame(['deposited' => 'facture.docx', 'version' => 1], array_slice($this->answered(), 0, 2));
        $this->claude->reply('Voici la facture.');
        $this->assertState('succeeded', $this->close($mission));
        self::assertSame('PK facture', $this->bytesOf($this->onlyDocument()));
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
    public static function whatCannotBeHandedOver(): iterable
    {
        yield 'a file it did not save' => [['filename' => 'facture.docx'], 'Aucun fichier « facture.docx » dans /mnt/session/outputs/'];
        yield 'a Word file written as a text' => [['filename' => 'facture.docx', 'content' => 'Facture'], 'sans « content »'];
        yield 'a correction to nothing' => [
            ['filename' => 'lettre.md', 'edits' => [['old_string' => 'a', 'new_string' => 'b']]],
            'Aucun livrable « lettre.md »',
        ];
        yield 'too long a text' => [['filename' => 'long.md', 'content' => str_repeat('é', 60000)], 'enregistre-le dans'];
    }

    /** @dataProvider whatCannotBeHandedOver */
    public function testTheAgentIsToldHowToHandItOver(array $deposit, string $told): void
    {
        $mission = $this->pass($this->give('Fais la facture de Marc.'));
        $this->claude->call([[MissionTools::DELIVERABLE, $deposit]]);
        $mission = $this->pass($mission);
        self::assertStringContainsString($told, $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        $this->assertState('running', $mission);
        self::assertSame([], $this->rows($mission));
    }

    // ---- Helpers ---------------------------------------------------------------------------------------------------

    /** From the request to the answer, a deliverable handed over on the way; $bytes is the file it saved for it. */
    private function handsOver(string $asked, array $deposit, ?string $bytes = null): array
    {
        $mission = $this->speaks($this->give($asked));
        if ($bytes !== null) {
            $this->claude->save($deposit['filename'], $bytes);
        }
        $this->claude->call([[MissionTools::DELIVERABLE, $deposit]]);
        $mission = $this->pass($mission);
        $this->claude->reply('Voici le document.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);

        return $mission;
    }

    /** Passes until the Agent is at work: a work that goes on in the same session takes one more. */
    private function speaks(array $mission): array
    {
        $mission = $this->pass($mission);

        return $this->claude->current()['status'] === 'running' ? $mission : $this->pass($mission);
    }

    /** @return array<string,mixed> what the last action answered */
    private function answered(): array
    {
        $results = $this->claude->sent('user.custom_tool_result');

        return json_decode(end($results)['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    private function onlyDocument(): DocumentEntity
    {
        $documents = array_filter($this->library, static fn (object $item): bool =>
            $item instanceof DocumentEntity && $item->getMeta('agent_answer') === null);
        self::assertCount(1, $documents);

        return current($documents);
    }

    private function shownInTheChat(): ArtifactEntity
    {
        $shown = array_filter($this->library, static fn (object $item): bool => $item instanceof ArtifactEntity);
        self::assertCount(1, $shown);

        return current($shown);
    }

    private function bytesOf(DocumentEntity $document): string
    {
        return $this->stored[$document->getAttachment()->getObjectKey()->value];
    }

    /** @return list<array<string,mixed>> the deliverables of a work */
    private function rows(array $mission): array
    {
        return array_values(array_filter(
            iterator_to_array($this->store->all('artifact', $mission['workspace_id'], $mission['id']), false),
            static fn (array $row): bool => isset($row['payload']['path']),
        ));
    }

    /**
     * The database leaves out a version that shows what the last one did (DocumentVersionsTest): not this bench.
     *
     * @return list<string> the texts of a document's history
     */
    private function history(DocumentEntity $document): array
    {
        $texts = [];
        foreach ($this->versions as $version) {
            if ($version->getDocument() === $document && end($texts) !== $version->getContent()) {
                $texts[] = $version->getContent();
            }
        }

        return $texts;
    }
}
