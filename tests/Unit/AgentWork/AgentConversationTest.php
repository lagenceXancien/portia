<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\ValueObjects\{AccessRole, PrincipalType, ResourceType};
use AgentWork\Application\MissionProviderCleanup;
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\Privacy\AgentsPrivacyErasureAdapter;
use Ai\Domain\ValueObjects\Parts\{PartCollection, TextPart, ToolPart};
use PHPUnit\Framework\TestCase;
use Tests\Support\AgentBench;
use User\Domain\Entities\UserEntity;

/** One conversation, one session: the Agent goes on where it was, and nothing it did is done twice. */
final class AgentConversationTest extends TestCase
{
    use AgentBench;

    protected function setUp(): void
    {
        $this->openBench();
    }

    public function testTheNextRequestGoesOnInTheSameSession(): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Le devis Dupont est prêt : 1 200 €.', cents: 30);
        $second = $this->exchange('Baisse de 10 %.', 'C’est fait : 1 080 €.', cents: 5);

        self::assertCount(1, $this->claude->sessions, 'the Agent remembers: it never starts again from a blank page');
        self::assertSame($first['payload']['session_id'], $second['payload']['session_id']);
        // Each work pays what it cost, not what the conversation cost.
        self::assertSame([[$first['id'], 330.0], [$second['id'], 55.0]], $this->credits->charged);

        [$opening, $next] = $this->claude->heard();
        self::assertStringEndsWith("\n\nPrépare le devis Dupont.", $opening);
        self::assertStringEndsWith("\n\nBaisse de 10 %.", $next);
        self::assertStringContainsString('Nous sommes le ', $next);
        self::assertStringNotContainsString('Mode « ', $next, 'only what changed is said again');
        self::assertStringNotContainsString('Dupont', $next, 'nor what the Agent heard or said itself');
        self::assertSame('Le devis Dupont est prêt : 1 200 €.', $this->store->answer($first));
        self::assertSame('C’est fait : 1 080 €.', $this->store->answer($second));
    }

    public function testThePersonIsHeardWordForWordWhateverTheChatMadeOfIt(): void
    {
        $asking = $this->write('Vas-y, mais « sobre » cette fois !');
        $mission = $this->pass($this->give($asking, more: ['task' => 'Refaire l’affiche du concert, plus sobre.']));

        $heard = $this->claude->heard()[0];
        self::assertStringEndsWith("\n\nVas-y, mais « sobre » cette fois !", $heard);
        self::assertStringContainsString('te confie ceci. Si le message demande aussi autre chose, un autre s’en charge : '
            . 'Refaire l’affiche du concert, plus sobre.', $heard);
        self::assertSame('Refaire l’affiche du concert, plus sobre.', $mission['payload']['prompt'], 'the name of the work');

        // What follows is not the Chat's any more, and a request given straight to the Agent has no go-between.
        $this->gesture($mission, 'message', ['text' => 'En bleu.']);
        $this->pass($mission);
        $this->claude->reply('La voici.');
        $this->claude->reply('Et en bleu.');
        $this->close($mission);
        $this->exchange('Merci, garde-la.', 'Gardée.');
        [, $more, $straight] = $this->claude->heard();
        self::assertStringNotContainsString('te confie ceci', $more . $straight);
        self::assertStringEndsWith("\n\nMerci, garde-la.", $straight);
    }

    public function testAQuestionOfTheChatLosesNothingOfTheRequest(): void
    {
        $asking = $this->write('Prépare le devis.', ['authorization_mode' => AuthorizationMode::AUTO],
            quote: 'Remise de 5 % au-delà de 10 tables');
        $asking->addFile($this->newFile('tarifs.csv', "Article;Prix\nTable;120"));
        $asked = $this->chatAnswers($asking, 'Une précision :');
        $asked->setParts(new PartCollection([new TextPart('Une précision :'), new ToolPart('call-1', 'ask_questions', [], 'result',
            (string) json_encode(['answers' => [['question' => 'Pour qui ?', 'selected' => ['Dupont'], 'other' => 'et fils'],
                ['question' => 'Pour quand ?', 'selected' => [], 'other' => null]]]))]));

        // The turn goes on from the question, once answered.
        $mission = $this->pass($this->give($asked, more: ['task' => 'Le devis de Dupont et fils.']));

        self::assertSame(AuthorizationMode::AUTO, $mission['payload']['authorization_mode']);
        self::assertSame("Article;Prix\nTable;120", $this->claude->files[$this->claude->current()['resources'][0]['file_id']]['bytes']);
        $heard = $this->claude->heard()[0];
        self::assertStringContainsString("- Pour qui ? → Dupont, et fils\n- Pour quand ? → (sans réponse)", $heard);
        self::assertStringContainsString('Remise de 5 % au-delà de 10 tables', $heard);
        self::assertStringContainsString('Joint à ce message, parmi tes documents de travail : tarifs.csv', $heard);
        self::assertStringEndsWith("\n\nPrépare le devis.", $heard);
        self::assertSame(1, substr_count($heard, 'Prépare le devis.'), 'its own message is not repeated to it');

        // Later on, another Agent knows the answers too.
        $this->claude->reply('Prêt.');
        $this->close($mission);
        $this->pass($this->give('Relis-le.', agentId: $this->newAgent('Juriste', 'Relit.')));
        self::assertStringContainsString("La personne a répondu aux questions du Chat :\n- Pour qui ? → Dupont, et fils",
            $this->claude->heard()[0]);
    }

    /** « Oui, confiez-le à Portia »: the work is what was asked before, with its limit, its settings and its files. */
    public function testOneClickHandsOverTheRequestItself(): void
    {
        $asked = $this->write('Prépare l’affiche du salon. 50 crédits maximum.');
        $asked->addMeta('library_sources', [(string) $this->newDocument('Salon', 'Le 12 mars')->getId()]);
        $asked->addMeta('studio_brief', ['kind' => 'image', 'model' => 'un-modele', 'params' => ['aspect_ratio' => '3:4']]);
        $this->chatAnswers($asked, 'J’ai lu le programme. Je confie l’affiche à Portia.', 'Oui, confiez-le à Portia');
        $request = ['authorization_mode' => AuthorizationMode::BYPASS];
        $mission = $this->pass($this->give('Oui, confiez-le à Portia', $request));

        self::assertSame('Prépare l’affiche du salon. 50 crédits maximum.', $mission['payload']['prompt']);
        self::assertEquals(50, $mission['payload']['credit_cap']);
        self::assertSame('3:4', $mission['payload']['studio_brief']['params']['aspect_ratio']);
        self::assertSame(AuthorizationMode::BYPASS, $mission['payload']['authorization_mode'], 'chosen with the click');
        self::assertCount(1, $this->claude->current()['resources']);
        $heard = $this->claude->heard()[0];
        self::assertStringContainsString('Assistant : J’ai lu le programme.', $heard);
        self::assertStringContainsString('« Salon » (document', $heard);
        self::assertStringContainsString("\n\nPrépare l’affiche du salon. 50 crédits maximum.", $heard);

        // The same words written about something else are words.
        $this->claude->reply('Voici l’affiche.');
        $this->close($mission);
        $mission = $this->pass($this->give('Oui, confiez-le à Portia'), 2);
        self::assertSame('Oui, confiez-le à Portia', $mission['payload']['prompt']);
    }

    public function testFilesGivenEarlierInTheConversationAreStillThere(): void
    {
        $first = $this->write('Voici nos deux grilles.');
        $first->addFile($this->newFile('grille-2025.csv', 'Table;100'));
        $first->addFile($this->newFile('grille-2026.csv', 'Table;120'));
        $this->chatAnswers($first, 'Bien reçues.');
        $this->chatAnswers($this->write('Il fera beau demain ?'), 'Oui.');

        $asking = $this->write('Compare la seconde à celle-ci.', ['agent_id' => $this->agentId]);
        $asking->addFile($this->newFile('concurrent.csv', 'Table;90'));
        $this->pass($this->give($asking));

        self::assertSame(['Table;90', 'Table;100', 'Table;120'], array_map(
            fn (array $resource): string => $this->claude->files[$resource['file_id']]['bytes'],
            $this->claude->current()['resources'],
        ), 'its own first');
        self::assertStringContainsString('Joint à ce message, parmi tes documents de travail : concurrent.csv.', $this->claude->heard()[0]);
        self::assertStringContainsString('« grille-2026.csv »', $this->claude->heard()[0]);
    }

    public function testTheAgentCountsFromTheTimeWhereThePersonIs(): void
    {
        $asking = $this->write('Rappelle-moi ce soir.', ['agent_id' => $this->agentId]);
        $asking->addMeta('timezone', 'Pacific/Kiritimati');
        $mission = $this->pass($this->give($asking));

        self::assertSame('Pacific/Kiritimati', $mission['payload']['timezone']);
        $there = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, 'Pacific/Kiritimati');
        self::assertStringContainsString('Nous sommes le ' . $there->format(time()), $this->claude->heard()[0]);
        self::assertStringContainsString('(Pacific/Kiritimati)', $this->claude->heard()[0]);
    }

    public function testAnAgentIsToldWhatWasSaidWithoutIt(): void
    {
        $this->chatAnswers($this->write('Notre client s’appelle Dupont.'), 'C’est noté.');
        $this->exchange('Prépare son devis.', 'Le devis est prêt.');
        self::assertStringContainsString("Échange précédent dans cette conversation (pour information) :\n"
            . "Utilisateur : Notre client s’appelle Dupont.\n\nAssistant : C’est noté.\n</contexte>", $this->claude->heard()[0]);

        $this->chatAnswers($this->write('Son budget est de 900 €.'), 'Entendu.');
        $other = $this->newAgent('Juriste', 'Relit les contrats.');
        $mission = $this->pass($this->give('Relis les conditions.', agentId: $other));
        $this->claude->reply('Les conditions sont valables.');
        $this->close($mission);
        self::assertCount(2, $this->claude->sessions, 'another Agent has its own session');

        $this->exchange('Alors adapte-le.', 'Adapté : 900 €.');
        $heard = $this->claude->heard(array_key_first($this->claude->sessions));
        self::assertCount(2, $heard);
        self::assertStringContainsString("Dit dans la conversation depuis ton dernier message (pour information) :\n"
            . "Utilisateur : Son budget est de 900 €.\n\nAssistant : Entendu.\n\nUtilisateur : Relis les conditions.\n\n"
            . "Agent « Juriste » : Les conditions sont valables.\n</contexte>\n\nAlors adapte-le.", $heard[1]);
    }

    /** The web page it may open is one it was given in a message: a link said to the Chat reaches it in one. */
    public function testAnAgentIsToldTheLinksGivenAndWhatAnotherIsDoing(): void
    {
        $said = $this->write('Notre site est https://exemple.fr/tarifs');
        $this->chatAnswers($said, 'C’est noté.');
        $this->pass($this->give('Prépare le devis de Marc.'));
        $this->pass($this->give('Relis nos tarifs.', [], $this->newAgent('Rita', 'Tu relis.')));

        $heard = $this->claude->heard()[0];
        self::assertStringContainsString('https://exemple.fr/tarifs', $heard);
        self::assertStringContainsString('Agent « Portia » : (travaille encore à cette demande)', $heard);
        self::assertStringEndsWith('Relis nos tarifs.', $heard);
    }

    public function testDocumentsKeepTheirPlaceAndAreSentOnce(): void
    {
        $quote = $this->newDocument('Devis', 'Total : 1 200 €');
        $terms = $this->newDocument('Conditions', 'Paiement à 30 jours');
        $asking = $this->write('Relis le devis.', ['agent_id' => $this->agentId]);
        $asking->addMeta('library_sources', [(string) $quote->getId()]);
        $first = $this->pass($this->give($asking));
        $this->claude->reply('Relu.');
        $this->close($first);

        $asking = $this->write('Et avec ces conditions ?', ['agent_id' => $this->agentId]);
        $asking->addMeta('library_sources', [(string) $terms->getId()]);
        $second = $this->pass($this->give($asking), 2);

        self::assertCount(1, $this->claude->sessions);
        self::assertSame(
            [(string) $quote->getId(), (string) $terms->getId()],
            array_column($second['payload']['sources'], 'id'),
            'a number given to a document stays its own',
        );
        self::assertSame(['Total : 1 200 €', 'Paiement à 30 jours'], array_map(
            fn (array $resource): string => $this->claude->files[$resource['file_id']]['bytes'],
            $this->claude->current()['resources'],
        ), 'each is mounted once');
        self::assertStringContainsString('[1] « Conditions »', $this->claude->heard()[1]);
    }

    public function testAPhotoFromAPhoneIsShownLighterAndGivenWhole(): void
    {
        $image = imagecreatetruecolor(1000, 750);
        for ($dot = 0; $dot < 750000; $dot++) {
            imagesetpixel($image, $dot % 1000, intdiv($dot, 1000), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($image);
        $photo = $this->newPhoto('ticket.png', (string) ob_get_clean());
        self::assertGreaterThan(750000, strlen($this->stored['ticket.png']));

        $asking = $this->write('Combien ai-je payé ?', ['agent_id' => $this->agentId]);
        $asking->addMeta('library_sources', [(string) $photo->getId()]);
        $this->pass($this->give($asking));

        $sent = $this->claude->sent('user.message')[0]['content'];
        $shown = array_values(array_filter($sent, static fn (array $block): bool => $block['type'] === 'image'));
        self::assertCount(1, $shown);
        self::assertLessThanOrEqual(750000, strlen(base64_decode($shown[0]['source']['data'])));
        $file = $this->claude->current()['resources'][0];
        self::assertSame($this->stored['ticket.png'], $this->claude->files[$file['file_id']]['bytes']);
        self::assertStringContainsString($file['mount_path'], $this->claude->heard()[0]);
    }

    public function testALongConversationComesWithItsMessagesWordForWordOnce(): void
    {
        $this->chatAnswers($this->write('Le devis de Marc : 1 240 €, livré à Dakar.'), 'C’est noté.');
        $this->exchange('Prépare-le.', 'Le devis de Marc est prêt.');
        self::assertSame([], $this->claude->current()['resources'], 'told whole, it needs no document');

        foreach (range(1, 6) as $point) {
            $this->chatAnswers($this->write('Point ' . $point . '. ' . str_repeat('x', 7000)), 'Vu.');
        }
        // The session goes on, another one opens: each holds the messages once, the Agents' answers included.
        $this->exchange('Reprends le devis.', 'Repris.');
        $this->exchange('Et la livraison ?', 'À Dakar.');
        $other = $this->newAgent('Juriste', 'Relit les contrats.');
        $mission = $this->pass($this->give('Relis ce devis.', agentId: $other));
        $this->claude->reply('Relu.');
        $this->close($mission);

        self::assertCount(2, $this->claude->sessions);
        foreach ($this->claude->sessions as $session) {
            self::assertCount(1, $session['resources']);
            $written = $this->claude->files[$session['resources'][0]['file_id']]['bytes'];
            self::assertStringContainsString('Le devis de Marc : 1 240 €, livré à Dakar.', $written);
            self::assertStringContainsString('Agent « Portia » : Le devis de Marc est prêt.', $written);
        }
        self::assertStringContainsString('conversation, tous ses messages mot pour mot', $this->claude->heard()[0]);
        self::assertStringNotContainsString('1 240 €', $this->claude->heard()[0], 'too long to be told at once');
    }

    public function testNothingDoneInAWorkIsDoneAgainInTheNext(): void
    {
        $first = $this->pass($this->give('Envoie les ventes à Marc.'));
        $this->claude->call([['read_sales', []], ['send_mail', ['what' => 'Ventes']]]);
        $first = $this->pass($first);
        $asked = $this->waiting($first);
        self::assertSame(['send_mail'], array_column(array_column($asked, 'payload'), 'name'));
        $this->gateway->approve($asked[0], (string) $this->person->getId(), $asked[0]['payload']['fingerprint'], true);
        $first = $this->pass($first);
        $this->claude->save('ventes.md', '# Ventes');
        $this->claude->reply('Envoyé.');
        $first = $this->close($first);
        $this->assertState('succeeded', $first);
        self::assertSame(['read_sales', 'send_mail'], array_column($this->carriedOut, 0));
        self::assertSame(['ventes.md'], $this->delivered($first));

        $second = $this->pass($this->give('Et à Julie ?'), 2);
        $this->claude->save('julie.md', '# Pour Julie');
        $this->claude->reply('Pour Julie, il me faut son adresse.');
        $second = $this->close($second);
        $this->assertState('succeeded', $second);
        self::assertCount(2, $this->carriedOut, 'the mail to Marc does not leave a second time');
        self::assertCount(2, $this->claude->sent('user.custom_tool_result'));
        self::assertSame(['julie.md'], $this->delivered($second), 'nor is the first file delivered again');
    }

    /**
     * The request goes on in the same session whatever is cut, and wherever: nothing lost, nothing said twice.
     *
     * @testWith ["lost"]
     *           ["dropped"]
     */
    public function testACutAnywhereLosesNothingAndRepeatsNothing(string $incident): void
    {
        for ($at = 0; $at < 60; $at++) {
            $this->openBench();
            $document = $this->newDocument('Devis', 'Total : 1 200 €');
            $first = $this->exchange('Prépare le devis Dupont.', 'Prêt.', cents: 30);
            $asking = $this->write('Baisse de 10 %.', ['agent_id' => $this->agentId]);
            $asking->addMeta('library_sources', [(string) $document->getId()]);
            $second = $this->give($asking);

            $this->claude->cut($at, $incident);
            for ($pass = 0; $pass < 8 && $this->claude->current()['status'] !== 'running'; $pass++) {
                $second = $this->later($this->pass($second));
            }
            $this->claude->spend(5);
            $this->claude->reply('C’est fait.');
            for ($pass = 0; $pass < 6 && $second['payload']['charged_credits'] === null; $pass++) {
                $second = $this->later($this->pass($second));
            }

            $where = $incident . ' at request ' . $at;
            self::assertSame('succeeded', $second['status'], $where . ' ' . ($second['payload']['error'] ?? ''));
            self::assertCount(1, $this->claude->sessions, $where);
            self::assertCount(2, $this->claude->heard(), $where);
            self::assertCount(1, $this->claude->current()['resources'], $where);
            self::assertSame([[$first['id'], 330.0], [$second['id'], 55.0]], $this->credits->charged, $where);
            if (!$this->claude->happened()) {
                self::assertGreaterThan(15, $at, 'the cut went through the whole request');

                return;
            }
        }
        self::fail('The request never ends.');
    }

    /** @return iterable<string,array{0:\Closure}> what forbids going on in the session of the work before */
    public static function closedSessions(): iterable
    {
        yield 'its access was withdrawn' => [static fn (self $t, array $work) => $t->mark($work, ['context_revoked' => true])];
        yield 'its data was erased' => [static fn (self $t, array $work) => $t->mark($work, ['provider_deleted_at' => time()])];
        yield 'the engine refused its last turn' => [static fn (self $t, array $work) => $t->mark($work, ['error' => 'model_refused'])];
        yield 'it was shared with someone else' => [static fn (self $t, array $work) => $t->mark($work, ['collaborators' => ['someone']])];
        yield 'the Agent was changed' => [static fn (self $t) => $t->rewrite('Écrit en vers.')];
        yield 'it is too old' => [static function (self $t): void {
            $t->claude->sessions[array_key_last($t->claude->sessions)]['created_at'] = '2020-01-01T00:00:00Z';
        }];
        yield 'the engine deleted it' => [static function (self $t): void {
            $t->claude->next('GET', '/sessions/', 404);
        }];
        yield 'its last turn was not over' => [static function (self $t): void {
            $t->claude->sessions[array_key_last($t->claude->sessions)]['status'] = 'running';
        }];
    }

    /** @dataProvider closedSessions */
    public function testASessionThatCannotGoOnGivesWayToANewOne(\Closure $close): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Le devis est prêt.');
        $close($this, $first);

        $second = $this->exchange('Baisse de 10 %.', 'C’est fait.');
        $this->assertState('succeeded', $second);
        self::assertCount(2, $this->claude->sessions);
        self::assertStringContainsString("Utilisateur : Prépare le devis Dupont.\n\nAgent « Portia » : Le devis est prêt.",
            $this->claude->heard()[0], 'it hears what the old one knew');
        self::assertSame(110.0, $this->credits->charged[1][1], 'and pays for itself alone');
    }

    public function testADocumentLostSinceClosesTheSessionThatKnowsIt(): void
    {
        $secret = $this->newDocument('Salaires', 'Claire : 3 000 €');
        $asking = $this->write('Lis ce document.', ['agent_id' => $this->agentId]);
        $asking->addMeta('library_sources', [(string) $secret->getId()]);
        $first = $this->pass($this->give($asking));
        $this->claude->reply('Lu.');
        $this->close($first);

        unset($this->library[(string) $secret->getId()]);
        $this->exchange('Que retiens-tu ?', 'Rien de plus.');
        self::assertCount(2, $this->claude->sessions, 'what it read is no longer for this person');
    }

    public function testAnEngineThatRefusesToGoOnIsAskedForANewSession(): void
    {
        $this->exchange('Prépare le devis Dupont.', 'Le devis est prêt.');
        $second = $this->give('Baisse de 10 %.');
        $this->claude->next('POST', '/sessions/' . $this->claude->current()['id'], 400);
        $second = $this->pass($second, 2);

        self::assertCount(2, $this->claude->sessions);
        self::assertStringContainsString('Agent « Portia » : Le devis est prêt.', $this->claude->heard()[0]);
        $this->claude->reply('C’est fait.');
        $this->assertState('succeeded', $this->close($second));
    }

    public function testAMessageWrittenAgainGoesOnFromWhatPrecedesIt(): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Le devis est prêt.');
        $answer = $this->conversation->getLastMessage();
        $this->exchange('Baisse de 10 %.', 'C’est fait : 1 080 €.');

        // The person writes the second message again: its first version, and what followed, are no longer there.
        $third = $this->pass($this->give($this->write('Baisse de 20 %.', ['agent_id' => $this->agentId], $answer)));
        self::assertSame($first['id'], $third['payload']['continues']);
        self::assertCount(2, $this->claude->sessions);
        self::assertStringContainsString('Agent « Portia » : Le devis est prêt.', $this->claude->heard()[0]);
        self::assertStringNotContainsString('1 080', $this->claude->heard()[0]);
    }

    public function testAfterTheEngineSummedUpTheConversationTheContextIsSaidAgain(): void
    {
        $first = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->claude->sumUp();
        $this->claude->reply('Prêt.');
        $this->close($first);

        $this->exchange('Baisse de 10 %.', 'Fait.');
        self::assertStringContainsString('Mode « Demander mon accord »', $this->claude->heard()[1]);
        $this->exchange('Encore 5 %.', 'Fait.');
        self::assertStringNotContainsString('Mode « ', $this->claude->heard()[2], 'once is enough');
    }

    public function testAHeavyConversationLeftForAWhileStartsAgainFromWhatWasSaid(): void
    {
        $first = $this->pass($this->give('Compare ces dix offres.'));
        $this->claude->reads(180000);
        $this->claude->reply('Dupont est la moins chère.');
        $first = $this->close($first);
        self::assertSame(180000, $first['payload']['context_tokens']);

        $second = $this->exchange('Et la suivante ?', 'Martin.');
        self::assertCount(1, $this->claude->sessions, 'answered at once, the engine still has it all in mind');

        $this->mark($second, ['context_tokens' => 180000, 'finished_at' => time() - 600]);
        $this->exchange('Plus court.', 'Dupont.');
        self::assertCount(2, $this->claude->sessions, 'ten minutes later it would be read again at full price');
        self::assertStringContainsString('Dupont est la moins chère.', $this->claude->heard()[0]);
    }

    public function testEachWorkHearsItsOwnLimit(): void
    {
        $this->exchange('Compare deux offres. 500 crédits maximum.', 'Comparées.');
        $this->exchange('Ajoute une troisième. 500 crédits maximum.', 'Ajoutée.');
        $this->exchange('Merci.', 'Avec plaisir.');
        [$first, $second, $last] = $this->claude->heard();
        self::assertStringContainsString('pour ce travail : 500 crédits.', $first);
        self::assertStringContainsString('pour ce travail : 500 crédits.', $second, 'the same limit, for another work');
        self::assertStringNotContainsString('pour ce travail : ', $last, 'an automatic budget follows the work');
    }

    public function testAChangeOfModeIsHeardAndObeyed(): void
    {
        $this->exchange('Prépare le devis Dupont.', 'Prêt.');
        $before = $this->toolNames();
        $second = $this->pass($this->give('Envoie-le.', ['authorization_mode' => AuthorizationMode::BYPASS]), 2);
        self::assertStringContainsString('Mode « Accès complet »', $this->claude->heard()[1]);
        self::assertStringContainsString('Personne ne répondra à une question', $this->claude->heard()[1]);
        self::assertSame($before, $this->toolNames(), 'a list that changes is the whole conversation read again');
        $this->claude->call([['ask_user', ['question' => 'À qui ?', 'options' => ['Dupont', 'Durand']]]]);
        $second = $this->pass($second);
        self::assertStringContainsString('tranche toi-même', $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        $this->claude->call([['send_mail', ['what' => 'Devis']]]);
        $this->pass($second);
        self::assertSame(['send_mail'], array_column($this->carriedOut, 0));
    }

    public function testARestartedServerFindsTheWorkWhereItWas(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.', ['authorization_mode' => AuthorizationMode::BYPASS]));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $this->claude->next('POST', '/events', 'lost');
        $mission = $this->pass($mission);

        $this->assemble();
        $mission = $this->later($mission);
        $mission = $this->pass($mission);
        $this->claude->reply('Envoyé.');
        $this->assertState('succeeded', $this->close($mission));
        self::assertCount(1, $this->carriedOut);
        self::assertCount(1, $this->claude->sent('user.custom_tool_result'));
    }

    public function testARequestMadeWhileTheAgentWorksIsPassedOnToIt(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $terms = $this->newDocument('Conditions', 'Paiement à 30 jours');
        $asking = $this->write('Ajoute ces conditions.', ['agent_id' => $this->agentId]);
        $asking->addMeta('library_sources', [(string) $terms->getId()]);
        $request = ['agent_id' => $this->agentId, 'task' => 'Ajoute ces conditions.'];
        $result = $this->chat()->run($asking, $request);
        self::assertSame(['passed_on', $mission['id'], 'Portia'], [$result['status'], $result['mission_id'], $result['agent']]);
        self::assertSame($result, $this->chat()->run($asking, $request), 'the same turn again passes nothing on twice');

        $mission = $this->pass($mission);
        self::assertCount(1, $this->store->list('mission', $mission['workspace_id']));
        self::assertCount(2, $this->claude->heard());
        self::assertStringEndsWith("\n\nAjoute ces conditions.", $this->claude->heard()[1]);
        self::assertCount(1, $this->claude->current()['resources']);
        $this->claude->reply('Devis prêt.');
        $this->claude->reply('Avec les conditions.');
        $this->assertState('succeeded', $this->close($mission));

        // Stopped at its budget, it hears nothing more: the next request starts with its own.
        $parked = $this->mark($this->give('Et le devis Durand.'), []);
        $parked['status'] = 'waiting_budget';
        $this->store->save($parked);
        self::assertNotSame($parked['id'], $this->give('Alors celui de Martin.')['id']);
    }

    public function testARequestPassedOnBringsItsOwnTerms(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.', ['authorization_mode' => AuthorizationMode::BYPASS]));
        $this->claude->remark('Je lis les prix.');
        $this->claude->spend(10);
        $mission = $this->pass($mission);
        $asking = $this->write('Envoie-le, mais demande-moi avant. 50 crédits maximum.', ['agent_id' => $this->agentId,
            'authorization_mode' => AuthorizationMode::MANUAL]);
        $result = $this->chat()->run($asking, ['agent_id' => $this->agentId, 'task' => 'Envoyer le devis.']);
        self::assertSame(['passed_on', $mission['id']], [$result['status'], $result['mission_id']]);

        $mission = $this->work($mission['id']);
        self::assertSame(AuthorizationMode::MANUAL, $mission['payload']['authorization_mode'], 'what Portia does obeys at once');
        self::assertEquals(160, $mission['payload']['credit_cap'], 'fifty more than what it had spent');
        self::assertFalse($mission['payload']['auto_budget'], 'and it stays there');
        $mission = $this->pass($mission);
        $heard = $this->claude->heard()[1];
        self::assertStringContainsString('Mode « Demander mon accord »', $heard);
        self::assertStringNotContainsString('Ton travail a été interrompu', $heard, 'nothing had to be cut');
        self::assertStringEndsWith("\n\nEnvoie-le, mais demande-moi avant. 50 crédits maximum.", $heard);

        $this->claude->reply('Le devis est prêt.');
        $this->claude->call([['send_mail', ['what' => 'Devis']]]);
        $mission = $this->pass($mission);
        $this->assertState('waiting_approval', $mission);
        self::assertSame([], $this->carriedOut);
        $this->decide($this->waiting($mission)[0], true);
        $mission = $this->pass($mission);
        $this->claude->reply('Envoyé.');
        $this->assertState('succeeded', $this->close($mission));
        self::assertSame([], $this->claude->sent('user.interrupt'));
    }

    public function testARequestPassedOnBringsItsStudioSettings(): void
    {
        $mission = $this->pass($this->give('Prépare l’affiche.'));
        $asking = $this->write('Fais-la en portrait.', ['agent_id' => $this->agentId]);
        $asking->addMeta('studio_brief', ['kind' => 'image', 'model' => 'un-modele', 'params' => ['aspect_ratio' => '3:4']]);
        $result = $this->chat()->run($asking, ['agent_id' => $this->agentId, 'task' => 'Affiche en portrait.']);
        self::assertSame('passed_on', $result['status']);
        $mission = $this->work($mission['id']);
        self::assertSame('3:4', $mission['payload']['studio_brief']['params']['aspect_ratio']);
    }

    public function testAnAcceptedPlanIsCarriedOutByTheWorkThatMadeIt(): void
    {
        $sandbox = 'native_tool:' . MissionStore::fingerprint([Provider::ANTHROPIC, $this->profile()['native_tools'][0]]);
        $agent = $this->newAgent('Analyste', 'Tient les classeurs.', ['resources' => [$sandbox]]);
        $offered = fn (): array => array_map(static fn (array $tool): array => [$tool['name'] ?? $tool['type'],
            array_column(array_filter($tool['configs'] ?? [], static fn (array $one): bool => $one['enabled'] ?? true), 'name')],
            $this->claude->current()['agent']['tools']);
        $mission = $this->pass($this->give('Refais le classeur.', ['authorization_mode' => AuthorizationMode::PLAN], $agent));
        $before = $offered();
        $read = $this->claude->ask('read', ['file_path' => '/mnt/session/uploads/ventes.xlsx']);
        $mission = $this->pass($mission);
        $this->decide($this->waiting($mission)[0], true);
        $mission = $this->pass($mission);
        self::assertSame($read, $this->claude->sent('user.tool_confirmation')[0]['tool_use_id']);
        // The person says yes before its turn is quite over.
        $this->claude->remark('Voici le plan.');
        $asking = $this->write('Vas-y.', ['agent_id' => $agent, 'authorization_mode' => AuthorizationMode::AUTO]);
        $result = $this->chat()->run($asking, ['agent_id' => $agent, 'task' => 'Vas-y.']);
        self::assertSame('passed_on', $result['status']);
        $mission = $this->pass($mission, 2);
        self::assertSame($before, $offered(), 'from the plan to the work, nothing is read again');
        self::assertStringContainsString('Mode « Décider pour moi »', $this->claude->heard()[1]);
        $this->claude->reply('Classeur refait.');
        $this->assertState('succeeded', $this->toTheEnd($mission));
    }

    public function testAPlanOnceReadIsCarriedOutWithoutAskingForEachStep(): void
    {
        $plan = $this->pass($this->give('Un projet pour la boulangerie.', ['authorization_mode' => AuthorizationMode::PLAN]));
        $this->claude->reply('Voici le plan.');
        $this->assertState('succeeded', $this->toTheEnd($plan));
        $work = $this->pass($this->give('Plan approuvé : réalise-le.', ['authorization_mode' => AuthorizationMode::MANUAL]));
        self::assertSame([\AgentWork\Application\MissionTools::WRITE], $work['payload']['preauthorized_tools']);
        $this->claude->reply('C’est fait.');
        $this->toTheEnd($work);

        // Only the work of that plan: the next request asks again.
        $next = $this->give('Et un autre.', ['authorization_mode' => AuthorizationMode::MANUAL]);
        self::assertArrayNotHasKey('preauthorized_tools', $next['payload']);
    }

    public function testAnAgentWithSpecialistsKeepsTheModeItStartedWith(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.', ['authorization_mode' => AuthorizationMode::BYPASS]));
        // Copies of itself take its own rights: the mode changes for all at once.
        $mission['payload']['configuration']['profile']['anthropic']['agents'] = [['type' => 'self']];
        $mission = $this->store->save($mission);
        $agent = $mission['payload']['configuration']['agent_definition_id'];
        $auto = ['authorization_mode' => AuthorizationMode::AUTO, 'agent_id' => $agent];
        $result = $this->chat()->run($this->write('Et Durand.', $auto), $auto + ['task' => 'Et Durand.']);
        self::assertSame('passed_on', $result['status']);
        $mission = $this->work($mission['id']);
        self::assertSame(AuthorizationMode::AUTO, $mission['payload']['authorization_mode']);

        $mission['payload']['configuration']['profile']['anthropic']['agents'] = [['type' => 'specialist',
            'model' => 'claude-opus-5-6', 'name' => 'Relecteur', 'instructions' => 'Relit.', 'tools' => []]];
        $mission = $this->store->save($mission);
        $next = $this->give('Envoie-le.', ['authorization_mode' => AuthorizationMode::MANUAL]);

        self::assertNotSame($mission['id'], $next['id'], 'the request has its own work, in its own mode');
        self::assertSame(AuthorizationMode::MANUAL, $next['payload']['authorization_mode']);
        self::assertSame(AuthorizationMode::AUTO, $this->work($mission['id'])['payload']['authorization_mode']);
    }

    public function testStopThenSomethingElseLosesNothing(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->claude->remark('Je lis les prix.');
        $this->gesture($mission, 'cancel');
        $next = $this->give('Fais plutôt celui de Durand.');
        self::assertNotSame($mission['id'], $next['id'], 'a stopped work takes nothing more');
        $next = $this->pass($next);
        self::assertSame('queued', $next['status'], 'the Agent lets go of the first');
        $this->assertState('cancelled', $this->toTheEnd($mission));

        $next = $this->pass($next, 2);
        self::assertCount(1, $this->claude->sessions, 'and remembers it');
        $heard = $this->claude->heard()[1];
        self::assertStringContainsString('La personne a arrêté ton travail précédent avant sa fin', $heard);
        self::assertStringEndsWith("\n\nFais plutôt celui de Durand.", $heard);
        $this->gesture($next, 'message', ['text' => 'En vert.']);
        $next = $this->pass($next);
        self::assertStringNotContainsString('a arrêté', $this->claude->heard()[2], 'said once');
        $this->claude->reply('Durand est prêt.');
        $this->claude->reply('En vert.');
        $this->assertState('succeeded', $this->close($next));
    }

    /** Two answers saved at the same time lose one another's line in the conversation: seen on screen, on 23/12. */
    public function testAWorkTheConversationForgotIsFoundAgain(): void
    {
        $this->exchange('Prépare le devis Dupont.', 'Le devis est prêt.');
        $this->conversation->addMeta('agent_work', []);
        $this->exchange('Et pour la livraison ?', 'Jeudi.');
        self::assertCount(1, $this->claude->sessions, 'the Agent goes on where it was');

        $this->conversation->addMeta('agent_work', []);
        $mission = $this->pass($this->give('Relance-le.'), 2);
        $this->conversation->addMeta('agent_work', []);
        $this->chat()->release($this->conversation);
        $this->close($this->work($mission['id']));
        $this->assertState('cancelled', $this->work($mission['id']));
    }

    public function testAStopThatLastsHoldsNobodyBack(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->gesture($mission, 'cancel');
        $next = $this->give('Fais plutôt celui de Durand.');
        $this->db->executeStatement('UPDATE agent_work_record SET created_at = created_at - 61 WHERE id = ?', [$next['id']]);
        $this->assertState('running', $this->pass($next));
        self::assertCount(2, $this->claude->sessions);
    }

    public function testTheSameTurnPlayedAgainAfterTheEndStartsNothing(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $asking = $this->write('En vert.', ['agent_id' => $this->agentId]);
        $request = ['agent_id' => $this->agentId, 'task' => 'En vert.'];
        $result = $this->chat()->run($asking, $request);
        $mission = $this->pass($mission);
        $this->claude->reply('Prêt.');
        $this->claude->reply('En vert.');
        $this->assertState('succeeded', $this->close($mission));

        self::assertSame($result, $this->chat()->run($asking, $request));
        self::assertCount(1, $this->store->list('mission', $mission['workspace_id']));
    }

    public function testAWorkHeldByAnUncertainOpeningSwallowsNoRequest(): void
    {
        $mission = $this->give('Prépare le devis Dupont.');
        $this->claude->next('POST', '/sessions', 'dropped');
        $mission = $this->pass($mission, 2);
        self::assertSame(['reconciliation', 'session_creation_requires_reconciliation'],
            [$mission['status'], $mission['payload']['error']]);
        self::assertFalse($this->missions::publicView($mission)['hears']);

        $next = $this->pass($this->give('Alors celui de Durand.'));
        self::assertNotSame($mission['id'], $next['id']);
        self::assertStringEndsWith("\n\nAlors celui de Durand.", $this->claude->heard()[0]);
    }

    public function testASessionStillAtWorkOutlivesItsFirstWork(): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Prêt.');
        $second = $this->pass($this->give('Baisse de 10 %.'), 2);
        self::assertCount(1, $this->claude->sessions);

        try {
            $this->cleanup->delete($this->mark($first, ['delete_requested' => true]));
            self::fail('The session was deleted under the work that uses it.');
        } catch (MissionException $error) {
            self::assertSame('session_in_use', $error->reason);
        }
        self::assertCount(1, $this->claude->sessions);
        $this->claude->reply('Fait.');
        $this->assertState('succeeded', $this->close($second));
    }

    public function testAnOlderWorkStartsAgainInItsOwnSessionWhenTheConversationWentOn(): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Prêt.');
        $this->exchange('Et celui de Durand.', 'Prêt aussi.');
        $again = $this->pass($this->startAgain($first, 'En vert.'), 2);

        self::assertCount(2, $this->claude->sessions, 'the conversation keeps the one it went on in');
        self::assertCount(1, $this->claude->heard());
        self::assertStringContainsString('Tu ouvres une session neuve', $this->claude->heard()[0]);
        self::assertStringContainsString('En vert.', $this->claude->heard()[0]);
        $this->claude->reply('En vert.');
        $this->assertState('succeeded', $this->close($again));
    }

    public function testWhatTheAgentNeverReadComesBackWithItsWork(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->gesture($mission, 'message', ['text' => 'Au format paysage.']);
        $mission = $this->toTheEnd($this->gesture($mission, 'cancel'));
        $this->assertState('cancelled', $mission);
        self::assertCount(1, $this->claude->heard());

        $mission = $this->pass($this->startAgain($mission, 'En vert.'));
        self::assertCount(1, $this->claude->sessions, 'it goes on where it was');
        self::assertStringContainsString("Au format paysage.\n\nEn vert.", $this->claude->heard()[1]);
        $this->claude->reply('Prêt.');
        $this->assertState('succeeded', $this->close($mission));
        self::assertCount(2, $this->claude->heard(), 'said once');
    }

    public function testAWorkTakenUpAgainGoesPastItsBudgetOnceMore(): void
    {
        $mission = $this->pass($this->give('Prépare le rapport.'));
        $this->claude->spend($this->claude->current()['budget']);
        $mission = $this->pass($mission);
        self::assertCount(2, $mission['payload']['reservations'], 'its budget followed the work');
        $this->claude->reply('Le rapport est prêt.');
        $mission = $this->close($mission);

        $mission = $this->pass($this->startAgain($mission, 'Ajoute les chiffres de novembre.'), 2);
        $this->claude->spend($this->claude->current()['budget'] - $this->claude->current()['spent']);
        $mission = $this->pass($mission);
        self::assertSame('running', $this->claude->current()['status'], 'and follows it again');
        $this->claude->spend(5);
        $this->claude->reply('Novembre est ajouté.');
        $mission = $this->close($mission);

        $this->assertState('succeeded', $mission);
        self::assertEqualsWithDelta($this->claude->current()['spent'] * 11, $mission['payload']['charged_credits'], 0.01);
        self::assertEqualsWithDelta(array_sum(array_column($this->credits->rows, 'paid')),
            $mission['payload']['charged_credits'], 0.01, 'each credit is counted once');
    }

    // ---- Other people --------------------------------------------------------------------------------------------

    public function testThoseAWorkIsSharedWithSpeakToItsAgent(): void
    {
        $paul = $this->newColleague('Paul');
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->gesture($mission, 'share', ['collaborators' => [(string) $paul->getId()]]);
        $this->gesture($mission, 'message', ['text' => 'Ajoute la TVA. 5 crédits maximum.', 'credit_cap' => 5,
            'authorization_mode' => AuthorizationMode::BYPASS], by: $paul);
        $then = $this->pass($mission);
        self::assertStringEndsWith("\n\nAjoute la TVA. 5 crédits maximum.", $this->claude->heard()[1]);
        $terms = static fn (array $work): array => [$work['payload']['authorization_mode'], $work['payload']['credit_cap']];
        self::assertSame($terms($mission), $terms($then), 'its freedom and its budget are its owner’s');

        // The next request is the person's alone again.
        $this->claude->reply('Devis prêt.');
        $this->claude->reply('TVA ajoutée.');
        $this->toTheEnd($mission);
        $this->exchange('Et le devis Martin ?', 'Le voici.');
        self::assertCount(2, $this->claude->sessions);
    }

    public function testNobodyQuestionsAnAgentOnWhatWasNotSharedWithThem(): void
    {
        $paul = $this->newColleague('Paul');
        $this->exchange('Lis mes e-mails.', 'Dupont menace de partir.');
        $second = $this->pass($this->give('Prépare la note de service.'), 2);
        self::assertCount(1, $this->claude->sessions, 'it remembers the e-mails');
        $this->gesture($second, 'share', ['collaborators' => [(string) $paul->getId()]]);

        $this->access->assert($this->work($second['id']), $this->workspace, $paul);
        $this->assertOnlyFollows($paul, $second);
        $this->claude->reply('La note est prête.');
        $this->assertState('succeeded', $this->close($second));
    }

    public function testALongConversationDoesNotKeepItsWorkFromBeingShared(): void
    {
        $paul = $this->newColleague('Paul');
        $this->chatAnswers($this->write('Voici le brief : ' . str_repeat('sobre et clair. ', 800)), 'Bien reçu.');
        $mission = $this->pass($this->give('Prépare la note de cadrage.'));
        $itself = ['type' => 'library_item', 'id' => (string) $this->conversation->getId()];
        self::assertContains($itself, $mission['payload']['sources'], 'the Agent holds the whole conversation');

        $this->gesture($mission, 'share', ['collaborators' => [(string) $paul->getId()]]);
        $this->access->assert($this->work($mission['id']), $this->workspace, $paul);
        $this->assertOnlyFollows($paul, $mission);
        $this->assertState('running', $this->pass($mission));

        // Someone who may read the conversation may speak of it.
        $this->grants[] = new ResourceAccessGrantEntity($this->workspace, ResourceType::LIBRARY_ITEM,
            $this->conversation->getId(), PrincipalType::USER, $paul->getId(), AccessRole::VIEWER, $this->person);
        $this->gesture($mission, 'message', ['text' => 'Plus court.'], by: $paul);
        $this->pass($mission);
        self::assertStringEndsWith("\n\nPlus court.", $this->claude->heard()[1]);
    }

    public function testAProjectsTeamNeverMeetsWhatWasDoneOutsideIt(): void
    {
        $paul = $this->newColleague('Paul');
        $this->exchange('Lis mes e-mails.', 'Dupont menace de partir.');
        $this->newProject('Dupont', $paul);
        $second = $this->exchange('Fais le point du projet.', 'Le point est fait.');
        self::assertCount(2, $this->claude->sessions, 'its editors answer the Agent: it starts from a blank page');

        $third = $this->pass($this->give('Et la semaine prochaine ?'), 2);
        self::assertCount(2, $this->claude->sessions, 'and goes on in it from then on');
        // Its editors open its card, answer it and write to it, though nobody shared it with them.
        $this->access->assert($third, $this->workspace, $paul);
        $this->gesture($third, 'message', ['text' => 'Livraison lundi.'], by: $paul);
        $written = current($this->store->list('command', (string) $this->workspace->getId(), $third['id']))['payload'];
        self::assertSame('Paul', $this->access->otherWriter($written, $this->person), 'its page says who wrote');
        self::assertNull($this->access->otherWriter($written, $paul), 'one’s own words need no name');
        $this->pass($third);
        self::assertStringEndsWith("\n\nLivraison lundi.", $this->claude->heard()[2]);
        $this->expectExceptionMessage('mission_not_found');
        $this->access->assert($second, $this->workspace, $this->newColleague('Zoe'));
    }

    private function assertOnlyFollows(UserEntity $person, array $mission): void
    {
        foreach (['message' => ['text' => 'Que sais-tu ?'], 'pause' => []] as $action => $input) {
            try {
                $this->gesture($mission, $action, $input, by: $person);
                self::fail($action . ' was taken');
            } catch (MissionException $error) {
                self::assertSame([403, 'mission_read_only'], [$error->httpStatus, $error->reason]);
            }
        }
    }

    public function testErasingAPersonStopsEveryWorkBeforeTheirSessionGoes(): void
    {
        $first = $this->exchange('Prépare le devis Dupont.', 'Prêt.');
        $second = $this->pass($this->give('Baisse de 10 %.'), 2);
        self::assertSame('running', $second['status']);

        $openai = new AgentsClient($this->claude->client(), 'test');
        $erasure = new AgentsPrivacyErasureAdapter($this->store, $openai, $this->db, null, null,
            new MissionProviderCleanup($this->store, $openai, $this->cleanup));
        try {
            $erasure->erase((string) $this->person->getId());
            self::fail('A session at work was deleted before it stopped.');
        } catch (MissionException $error) {
            self::assertSame('provider_stop_pending', $error->reason);
            self::assertSame('cancelled', $this->work($second['id'])['status'], 'nothing goes on meanwhile');
        }
        $erasure->erase((string) $this->person->getId());
        self::assertSame([], $this->claude->sessions);
        self::assertSame([], $this->store->list('mission', $first['workspace_id']));
    }

    /** The person takes up a finished work again. */
    private function startAgain(array $mission, string $remark): array
    {
        return $this->missions->resume($mission, $this->workspace, $this->person, ['confirm_context' => true,
            'prompt' => $mission['payload']['prompt'], 'remark' => $remark, 'sources' => $mission['payload']['sources']], 'again-1');
    }

    /** @return list<string> */
    private function delivered(array $mission): array
    {
        $names = [];
        foreach ($this->store->list('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            if (isset($artifact['payload']['path'])) {
                $names[] = basename($artifact['payload']['path']);
            }
        }

        return $names;
    }

    public function rewrite(string $instructions): void
    {
        $definition = $this->definitions->read($this->person, $this->agentId);
        $this->definitions->save($this->person, ['instructions' => $instructions] + $definition, 'agent-rewritten', $this->agentId);
    }

    /** @return list<string> what the Agent may do now */
    private function toolNames(): array
    {
        return array_column($this->claude->current()['agent']['tools'], 'name');
    }
}
