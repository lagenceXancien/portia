<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionTools;
use AgentWork\Application\OperationReconciliation;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Domain\MissionException;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\AgentBench;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};

/** The person writes, pauses, redirects, adds a document while the Agent works: heard once, at once, nothing redone. */
final class AgentGesturesTest extends TestCase
{
    use AgentBench;

    private const QUESTION = ['question' => 'Quelle remise ?', 'options' => ['10 %', '15 %'],
        'more_questions' => [['question' => 'Pour quelle date ?', 'options' => ['Lundi', 'Mardi']]]];

    protected function setUp(): void
    {
        $this->openBench();
    }

    // ---- To write is to answer ------------------------------------------------------------------------------------

    public function testAMessageAnswersTheQuestionThatWaits(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        [$call] = $this->claude->call([[MissionTools::ELICITATION, self::QUESTION]]);
        $mission = $this->pass($mission);
        $this->assertState('waiting_user', $mission);

        $woken = $this->launcher->woken;
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Aucune, et pour jeudi.']));
        self::assertSame($woken + 1, $this->launcher->woken, 'the Agent goes on at once');
        [$answer] = $this->claude->sent('user.custom_tool_result');
        self::assertSame($call, $answer['custom_tool_use_id']);
        $said = json_decode($answer['content'][0]['text'], true);
        self::assertSame('Aucune, et pour jeudi.', $said['text']);
        self::assertSame('Voir la réponse à la première question.', $said['more'][0]['text']);
        self::assertCount(1, $this->claude->heard(), 'the words never leave by two roads');

        $this->claude->reply('Devis prêt.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertCount(1, $this->claude->heard());
        self::assertSame(
            [
                [false, 'Quelle remise ?'], [false, 'Pour quelle date ?'], [true, 'Aucune, et pour jeudi.'],
                [false, 'Devis prêt.'],
            ],
            $this->store->exchange($mission),
        );
        self::assertSame('Devis prêt.', $this->store->answer($mission), 'what it asked on the way is not its answer');
    }

    public function testWhatIsChosenOnACardIsToldWithItsQuestion(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->claude->call([[MissionTools::ELICITATION, self::QUESTION]]);
        $mission = $this->pass($mission);
        [$asked] = $this->waiting($mission);
        $this->gateway->answer($asked, (string) $this->person->getId(), $asked['payload']['fingerprint'], ['10 %'], '',
            [['selected' => [], 'text' => 'Jeudi']]);
        $mission = $this->pass($mission);
        $this->claude->reply('Devis prêt.');
        $mission = $this->close($mission);

        $told = [
            [false, 'Quelle remise ?'], [true, '10 %'], [false, 'Pour quelle date ?'], [true, 'Jeudi'],
            [false, 'Devis prêt.'],
        ];
        self::assertSame($told, $this->store->exchange($mission));
        // « Jeudi » alone would mean nothing to the Agent that goes on from there.
        $this->pass($this->give('Fais-en une note.', agentId: $this->newAgent('Rédacteur', 'Écrit les notes.')));
        self::assertStringContainsString(
            "Agent « Portia » : Pour quelle date ?\n\nUtilisateur : Jeudi",
            $this->claude->heard()[0],
        );
    }

    public function testAMessageTakesThePlaceOfAnApprovalWithoutGivingIt(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes à Marc.'));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        $this->assertState('waiting_approval', $mission);

        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Oui, mais avec le total.']));
        self::assertSame([], $this->carriedOut, 'nothing written stands for the click on « Allow »');
        $answer = $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text'];
        self::assertStringContainsString('La personne a écrit : « Oui, mais avec le total. »', $answer);
        self::assertStringContainsString('Ces mots ne lancent pas l’action', $answer);

        // The same action may be asked again: it was not refused.
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        [$asked] = $this->waiting($mission);
        $this->decide($asked, true);
        $mission = $this->pass($mission);
        self::assertSame([['send_mail', ['what' => 'Ventes']]], $this->carriedOut);
        $this->claude->reply('Envoyé.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testEachActionTellsThatItRunsThenHowItEnded(): void
    {
        $states = function (array $mission): array {
            $lines = array_reverse([...$this->store->all('item', $mission['workspace_id'], $mission['id'])]);

            return array_column(array_map(
                static fn (array $line): array => [$line['payload']['item']['name'] ?? 'words', $line['status']],
                $lines,
            ), 1, 0);
        };
        $mission = $this->pass($this->give('Lis les ventes, puis envoie-les.'));
        $this->claude->call([['read_sales', []], ['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        self::assertSame(['read_sales' => 'running', 'send_mail' => 'running'], $states($mission));

        $mission = $this->pass($mission);
        self::assertSame(['read_sales' => 'done', 'send_mail' => 'running'], $states($mission));
        [$asked] = $this->waiting($mission);
        $this->decide($asked, false, 'Demain plutôt.');
        $mission = $this->pass($mission, 2);
        self::assertSame(['read_sales' => 'done', 'send_mail' => 'rejected'], $states($mission));
        // What was read arrives as it is; what was not done says so, with its reason.
        [$read, $refused] = $this->claude->sent('user.custom_tool_result');
        self::assertSame('read_sales : fait', $read['content'][0]['text']);
        self::assertArrayNotHasKey('is_error', $read);
        self::assertTrue($refused['is_error']);
        self::assertStringContainsString('Demain plutôt.', $refused['content'][0]['text']);
        // Its line in the thread keeps who decided, once the card is gone.
        $lines = $this->store->all('item', $mission['workspace_id'], $mission['id']);
        $line = array_column(array_column(array_column([...$lines], 'payload'), 'item'), 'id', 'name')['send_mail'];
        self::assertSame(
            [$line => ['allowed' => false, 'actor_id' => $mission['owner_id']]],
            $this->store->decisions($mission),
        );
    }

    public function testOneMessageAnswersEverythingThatWaits(): void
    {
        $mission = $this->pass($this->give('Prépare et envoie le devis.'));
        $this->claude->call([['send_mail', ['what' => 'Devis']], [MissionTools::ELICITATION, self::QUESTION]]);
        $mission = $this->pass($mission);
        self::assertCount(2, $this->waiting($mission));

        $this->pass($this->gesture($mission, 'message', ['text' => 'Finalement, laisse tomber.']));
        [$mail, $question] = array_map(static fn (array $sent): string => $sent['content'][0]['text'],
            $this->claude->sent('user.custom_tool_result'));
        self::assertStringContainsString('Finalement, laisse tomber.', $question);
        self::assertStringContainsString('tu le lis dans la réponse à ton autre demande', $mail);
        self::assertSame([], $this->carriedOut);
    }

    public function testWordsTooLongForARefusalFollowItAsAMessage(): void
    {
        $mission = $this->pass($this->give('Range les fichiers.'));
        $call = $this->claude->ask('bash', ['command' => 'rm -r archives']);
        $mission = $this->pass($mission);
        $this->assertState('waiting_approval', $mission);

        $long = 'Garde les archives. ' . str_repeat('Voici pourquoi. ', 600);
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => $long]));
        [$refusal] = $this->claude->sent('user.tool_confirmation');
        self::assertSame([$call, 'deny'], [$refusal['tool_use_id'], $refusal['result']]);
        self::assertLessThan(10000, mb_strlen($refusal['deny_message']));
        self::assertStringContainsString('qui te parvient juste après', $refusal['deny_message']);
        $this->pass($mission);
        self::assertStringEndsWith(trim($long), $this->claude->heard()[1]);
    }

    public function testOnlyWhoMayAnswerAnswers(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->claude->call([[MissionTools::ELICITATION, self::QUESTION]]);
        $mission = $this->pass($mission);
        $reader = $this->store->create('command', $mission['workspace_id'], '019f50c7-4ab7-713a-8f0f-5938eed88492', 'theirs',
            ['type' => 'message', 'text' => '15 %'], $mission['id']);

        self::assertFalse($this->gateway->said($mission, $reader));
        self::assertCount(1, $this->waiting($mission));
    }

    // ---- To change how far it goes alone ---------------------------------------------------------------------------

    public function testAModeChosenDuringTheWorkHoldsFromThereOn(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes, puis le devis.', ['authorization_mode' => AuthorizationMode::BYPASS]));
        $before = $this->claude->current()['agent']['tools'];
        $mission = $this->pass($this->gesture($mission, 'mode', ['authorization_mode' => AuthorizationMode::MANUAL]));
        // What Portia does obeys the person at once: nothing has to be cut, nor read again.
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        $this->assertState('waiting_approval', $mission);
        self::assertSame([], $this->carriedOut);
        self::assertSame(array_column($before, 'name'), array_column($this->claude->current()['agent']['tools'], 'name'));

        $this->decide($this->waiting($mission)[0], true);
        $mission = $this->pass($mission, 3);
        self::assertCount(1, $this->claude->heard(), 'it was not disturbed');
        self::assertSame([], $this->claude->sent('user.interrupt'));
        self::assertCount(1, $this->claude->sent('user.custom_tool_result'));

        $this->claude->reply('Les ventes sont parties.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertSame([[false, 'Les ventes sont parties.']], $this->store->exchange($mission), 'nobody wrote anything');
    }

    /** To plan instead of doing, and the reverse, is another task: the turn under way ends for it. */
    public function testPlanningInsteadOfDoingIsToldToTheAgentAtOnce(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes, puis le devis.', ['authorization_mode' => AuthorizationMode::BYPASS]));
        $mission = $this->pass($this->gesture($mission, 'mode', ['authorization_mode' => AuthorizationMode::PLAN]), 3);
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        self::assertStringContainsString('Mode Planifier', $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        self::assertSame([], $this->carriedOut);

        $mission = $this->pass($this->gesture($mission, 'mode', ['authorization_mode' => AuthorizationMode::MANUAL]), 3);
        [, $planned, $held] = $this->claude->heard();
        self::assertStringContainsString('Tu travailles en mode plan', $planned);
        self::assertStringEndsWith('Reprends ton travail là où il s’est arrêté.', $planned);
        self::assertStringContainsString('Mode « Demander mon accord »', $held);
        self::assertCount(2, $this->claude->sent('user.interrupt'));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $this->assertState('waiting_approval', $this->pass($mission));
        self::assertSame([], $this->carriedOut);
    }

    public function testWhilePlanningAConnectionWritesNothingAndNobodyIsAsked(): void
    {
        $mission = $this->pass($this->give('Prépare la semaine.', ['authorization_mode' => AuthorizationMode::PLAN]));
        $this->claude->ask('create_event', ['title' => 'Point hebdomadaire'], 'mcp_0');
        $mission = $this->pass($mission);
        $answer = $this->claude->sent('user.tool_confirmation')[0];
        self::assertSame('deny', $answer['result']);
        self::assertStringContainsString('Mode Planifier', $answer['deny_message']);
        self::assertSame([], $this->waiting($mission));
        $this->assertState('running', $mission);
    }

    /** Seen for real on 24/12: the turn had just ended, and the Agent answered a second time that nothing was left. */
    public function testAModeOrAPauseThatComesAsTheTurnEndsAsksForNothingMore(): void
    {
        foreach (['mode' => ['authorization_mode' => AuthorizationMode::PLAN], 'pause' => []] as $gesture => $input) {
            $this->openBench();
            $mission = $this->pass($this->give('Envoie les ventes.'));
            $mission = $this->gesture($mission, $gesture, $input);
            // Read as running at the beginning of the pass, over when it comes to interrupt it.
            $this->claude->meanwhile(2, fn () => $this->claude->reply('Les ventes sont parties.'));
            $mission = $this->toTheEnd($mission);
            $this->assertState('succeeded', $mission);
            self::assertCount(1, $this->claude->heard(), $gesture);
            self::assertSame([[false, 'Les ventes sont parties.']], $this->store->exchange($mission), $gesture);
        }
    }

    /**
     * @testWith ["lost"]
     *           ["dropped"]
     */
    public function testACutWhileTheModeChangesLosesNothing(string $incident): void
    {
        for ($at = 0; $at < 40; $at++) {
            $this->openBench();
            $mission = $this->pass($this->give('Envoie les ventes.', ['authorization_mode' => AuthorizationMode::BYPASS]));
            // The engine lets what a connection does through by itself: the turn has to end for it to ask again.
            $mission['payload']['configuration']['mcp_connections'] = [['id' => 'agenda', 'name' => 'Agenda']];
            $mission = $this->store->save($mission);
            $this->gesture($mission, 'message', ['text' => 'Demande-moi avant.', 'authorization_mode' => AuthorizationMode::MANUAL]);
            $this->claude->cut($at, $incident);
            $mission = $this->passUntil(fn (): bool => count($this->claude->heard()) === 2, $mission);
            $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
            $mission = $this->passUntil(fn (array $work): bool => $work['status'] === 'waiting_approval', $mission);
            $where = $incident . ' ' . $at;
            self::assertSame([], $this->carriedOut, $where);
            self::assertStringContainsString('Mode « Demander mon accord »', $this->claude->heard()[1], $where);
            self::assertStringEndsWith("\n\nDemande-moi avant.", $this->claude->heard()[1], $where);
            $this->decide($this->waiting($mission)[0], true);
            $mission = $this->passUntil(fn (): bool => $this->claude->current()['status'] === 'running', $mission);
            $this->claude->reply('Envoyé.');
            self::assertSame('succeeded', $this->toTheEnd($mission)['status'], $where);
            self::assertCount(2, $this->claude->heard(), $where);
            self::assertCount(1, $this->carriedOut, $where);
            if (!$this->claude->happened()) {
                self::assertGreaterThan(8, $at, 'the cut went through the whole change');

                return;
            }
        }
        self::fail('The work never ends.');
    }

    public function testAModeTakenBackBeforeTheAgentKnewDisturbsNothing(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        $this->gesture($mission, 'mode', ['authorization_mode' => AuthorizationMode::BYPASS]);
        $mission = $this->pass($this->gesture($mission, 'mode', ['authorization_mode' => AuthorizationMode::MANUAL]));
        self::assertSame([], $this->claude->sent('user.interrupt'));
        self::assertArrayNotHasKey('session_mode', $mission['payload']);

        // Nor does one chosen before it began.
        $waiting = $this->gesture($this->give('Et le devis.', agentId: $this->newAgent('Rédacteur', 'Écrit.')), 'mode',
            ['authorization_mode' => AuthorizationMode::AUTO]);
        $this->pass($waiting);
        self::assertStringContainsString('Mode « Décider pour moi »', $this->claude->heard()[0]);
        self::assertSame([], $this->claude->sent('user.interrupt'));
    }

    public function testAMessageThatAsksForAPlanFollowsTheAnswerThatWaits(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        $mission = $this->gesture($mission, 'message', ['text' => 'Montre-moi d’abord un plan.',
            'authorization_mode' => AuthorizationMode::PLAN]);
        $this->pass($mission, 3);
        self::assertStringContainsString('qui te parvient juste après',
            $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        self::assertStringContainsString('Tu travailles en mode plan', $this->claude->heard()[1]);
        self::assertStringEndsWith("\n\nMontre-moi d’abord un plan.", $this->claude->heard()[1]);
        self::assertSame([], $this->carriedOut);
    }

    public function testWordsThatLeaveTheAgentFreeAnswerWhatWaits(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        $mission = $this->gesture($mission, 'message', ['text' => 'Vas-y, et ne me demande plus rien.',
            'authorization_mode' => AuthorizationMode::BYPASS]);
        $mission = $this->pass($mission);
        self::assertStringContainsString('Vas-y, et ne me demande plus rien.',
            $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        self::assertCount(1, $this->claude->heard(), 'said once, where the Agent waits');

        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        self::assertSame([['send_mail', ['what' => 'Ventes']]], $this->carriedOut);
        $this->claude->reply('Envoyé.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testOnlyItsOwnerDecidesHowFarAnAgentGoesAlone(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        try {
            $this->gesture($mission, 'mode', ['authorization_mode' => 'everything']);
            self::fail('An unknown mode was taken.');
        } catch (MissionException $error) {
            self::assertSame(422, $error->httpStatus);
        }
        $other = new UserEntity(new Email('paul@example.test'), new FirstName('Paul'), new LastName('Durand'));
        $this->people[(string) $other->getId()] = $other;
        $this->expectException(MissionException::class);
        $this->missions->command($this->work($mission['id']), $this->workspace, $other, 'mode',
            ['authorization_mode' => AuthorizationMode::BYPASS], 'gesture-of-paul');
    }

    public function testWordsReachTheAgentThatAskedThroughTheGateway(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        $this->gateway->call($this->work($mission['id']), 'send_mail', ['what' => 'Ventes'], 'mcp:mail');
        self::assertCount(1, $this->waiting($mission));
        $this->gesture($mission, 'message', ['text' => 'Plutôt lundi.']);
        self::assertSame([], $this->waiting($mission));
        $this->pass($mission);
        self::assertStringEndsWith("\n\nPlutôt lundi.", $this->claude->heard()[1]);
        self::assertSame([], $this->carriedOut);
    }

    // ---- To pause, to go on ---------------------------------------------------------------------------------------

    public function testAPauseStopsTheAgentWhereItIsAndResumingGoesOn(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->claude->remark('Je lis les ventes.');
        $this->claude->spend(20);

        $mission = $this->pass($this->gesture($mission, 'pause'));
        self::assertTrue($this->missions::publicView($mission)['pausing'] || $mission['status'] === 'paused');
        $mission = $this->pass($mission);
        $this->assertState('paused', $mission);
        self::assertSame([], $this->store->slotHolders(), 'it leaves its place to the others');
        $mission = $this->pass($mission, 3);
        self::assertCount(1, $this->claude->sent('user.interrupt'));
        $this->assertState('paused', $mission);
        self::assertNull($mission['payload']['charged_credits'], 'a pause is not an end');

        $mission = $this->pass($this->gesture($mission, 'resume', key: 'resume-1'));
        $this->gesture($mission, 'resume', key: 'resume-1');
        $heard = $this->claude->heard();
        self::assertCount(2, $heard);
        self::assertStringContainsString('Ton travail a été interrompu avant sa fin', $heard[1]);
        self::assertStringEndsWith('Reprends ton travail là où il s’est arrêté.', $heard[1]);
        $this->claude->spend(10);
        $this->claude->reply('Devis prêt.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertSame([[$mission['id'], 330.0]], $this->credits->charged);
        self::assertSame(
            [[false, 'Je lis les ventes.'], [false, 'Devis prêt.']],
            $this->store->exchange($mission),
            'what it had said before the pause stays said',
        );
    }

    public function testAMessageDuringAPauseSetsTheAgentGoingAgain(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $mission = $this->pass($this->gesture($mission, 'pause'), 2);
        $this->assertState('paused', $mission);

        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Fais plutôt celui de Durand.']));
        $heard = $this->claude->heard();
        self::assertCount(2, $heard);
        self::assertStringContainsString('Ton travail a été interrompu avant sa fin', $heard[1]);
        self::assertStringEndsWith("\n\nFais plutôt celui de Durand.", $heard[1]);

        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'En vert.']));
        self::assertStringNotContainsString('interrompu', $this->claude->sent('user.message')[2]['content'][0]['text'], 'said once');
        $this->claude->reply('Prêt.');
        $this->claude->reply('En vert.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAnApprovalDuringAPauseSetsTheAgentGoingAgain(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes.'));
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        $mission = $this->pass($this->gesture($mission, 'pause'));
        $this->assertState('paused', $mission);
        self::assertSame([], $this->claude->sent('user.interrupt'), 'an Agent that waits has nothing to interrupt');

        $mission = $this->pass($this->gesture($mission, 'resume'));
        $this->assertState('waiting_approval', $mission);
        self::assertCount(1, $this->claude->heard(), 'nor anything to be told');

        $this->gesture($mission, 'pause');
        [$asked] = $this->waiting($mission);
        $woken = $this->launcher->woken;
        $this->decide($asked, true);
        self::assertSame($woken + 1, $this->launcher->woken);
        $mission = $this->pass($mission);
        self::assertCount(1, $this->carriedOut);
        $this->claude->reply('Envoyé.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAPauseBeforeTheAgentBeganCostsNothing(): void
    {
        $mission = $this->gesture($this->give('Prépare le devis.'), 'pause');
        $mission = $this->pass($mission, 2);
        $this->assertState('paused', $mission);
        self::assertSame([], $this->claude->sessions);

        $mission = $this->pass($this->gesture($mission, 'resume'));
        self::assertCount(1, $this->claude->heard());
        $this->claude->reply('Prêt.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAPauseThatComesAfterTheEndDoesNotHoldTheResult(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->claude->reply('Prêt.');
        $mission = $this->close($this->gesture($mission, 'pause'));
        $this->assertState('succeeded', $mission);

        $this->expectExceptionMessage('create_new_mission_for_completed_work');
        $this->gesture($mission, 'pause');
    }

    public function testAPausedWorkCanStillBeStopped(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->claude->spend(10);
        $mission = $this->pass($this->gesture($mission, 'pause'), 2);
        $mission = $this->close($this->gesture($mission, 'cancel'));
        $this->assertState('cancelled', $mission);
        self::assertSame([[$mission['id'], 110.0]], $this->credits->charged);
    }

    public function testAWorkShortOfCreditsGoesOnByItselfOnceTheWorkspaceHasSome(): void
    {
        $mission = $this->pass($this->give('Analyse toutes les ventes.'));
        $this->workspace->setCreditCount(new CreditCount(0));
        $this->claude->spend(10_000);
        $mission = $this->pass($mission);
        $this->assertState('running', $mission);
        $this->claude->reply('Octobre est lu, novembre reste à lire.');
        $mission = $this->pass($mission, 2);
        $this->assertState('waiting_budget', $mission);
        self::assertSame('Octobre est lu, novembre reste à lire.', $this->store->answer($mission));
        self::assertTrue($this->missions::outOfCredits($mission, $this->workspace), 'credits are missing, not budget');

        // Not enough for one more step: nothing is held for it, and the page still says why it waits.
        $cap = $mission['payload']['credit_cap'];
        $this->workspace->setCreditCount(new CreditCount(300));
        $mission = $this->pass($mission);
        $this->assertState('waiting_budget', $mission);
        self::assertSame($cap, $mission['payload']['credit_cap']);
        self::assertTrue($this->missions::outOfCredits($mission, $this->workspace));

        $this->workspace->setCreditCount(new CreditCount(500_000));
        self::assertFalse($this->missions::outOfCredits($mission, $this->workspace));
        $mission = $this->pass($mission, 2);
        $this->assertState('running', $mission);
        self::assertStringContainsString('reprends là où tu t’es arrêté', $this->claude->heard()[2]);
        $this->claude->reply('Voici les ventes des deux mois.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAtItsLimitTheAgentHandsOverWhatItHasThenGoesOnWithMore(): void
    {
        // 24/12, the real trial: 90 credits signed, all spent in searches, and nothing handed over.
        $mission = $this->pass($this->give('Compare trois offres. 90 crédits maximum.'));
        self::assertStringContainsString('pour ce travail : 90 crédits.', $this->claude->heard()[0]);
        $this->claude->spend(10);
        $mission = $this->pass($mission);
        $this->assertState('running', $mission);
        self::assertStringContainsString('c’est ton dernier tour', $this->claude->heard()[1]);
        self::assertSame(26, (int) $this->claude->current()['budget'], 'twice a small limit at most, not 20 cents more');
        $events = $this->claude->received('POST', '/sessions/' . $this->claude->current()['id'] . '/events');
        self::assertSame(
            ['user.interrupt', 'user.message'],
            array_column(end($events)['events'], 'type'),
            'its budget raised, the turn it was in would search on',
        );

        $this->claude->spend(5);
        $this->claude->reply('Deux offres comparées, il manque la troisième.');
        $mission = $this->pass($mission, 2);
        $this->assertState('waiting_budget', $mission);
        self::assertSame('Deux offres comparées, il manque la troisième.', $this->store->answer($mission));
        self::assertCount(2, $this->claude->heard(), 'told once');

        // What the last turn cost beyond the limit is made up for first.
        $missing = $this->missions::publicView($mission)['budget_missing'];
        $input = ['additional_credits' => $missing, 'accept_credit_cap' => true];
        $mission = $this->pass($this->gesture($mission, 'budget', $input), 2);
        $this->assertState('running', $mission);
        self::assertCount(3, $this->claude->heard(), 'the person says it, and nobody else');
        self::assertStringContainsString('La personne a ajouté', $this->claude->heard()[2]);
        self::assertStringContainsString(
            'pour ce travail : ' . (90 + $missing) . ' crédits.',
            $this->claude->heard()[2],
        );
        $this->claude->spend(3);
        $this->claude->reply('Voici les trois offres comparées.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertSame([[$mission['id'], 198.0]], $this->credits->charged);
    }

    public function testAMessageBehindATurnThatEndedAtItsLimitWaitsForBudgetWithoutAnotherTurn(): void
    {
        $mission = $this->pass($this->give('Compare trois offres. 90 crédits maximum.'));
        $this->claude->reply('Voici les trois offres.');
        $this->claude->sessions[$this->claude->current()['id']]['spent'] = $this->claude->current()['budget'];
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Ajoute la TVA.']));
        $this->assertState('waiting_budget', $mission);
        self::assertCount(1, $this->claude->heard(), 'nothing was cut, there is nothing to hand over');
        self::assertSame('Voici les trois offres.', $this->store->answer($mission));

        $input = ['additional_credits' => 500, 'accept_credit_cap' => true];
        $mission = $this->pass($this->gesture($mission, 'budget', $input), 2);
        self::assertStringContainsString('Ajoute la TVA.', $this->claude->heard()[1]);
        $this->claude->reply('La TVA est ajoutée.');
        $this->claude->reply('Tout est fait.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAWorkStoppedAtItsLimitIsNeverChargedMoreThanIt(): void
    {
        $mission = $this->pass($this->give('Compare trois offres. 90 crédits maximum.'));
        $this->claude->spend(10);
        $mission = $this->pass($mission);
        $this->claude->spend(12);
        $this->claude->reply('Deux offres comparées, il manque la troisième.');
        $mission = $this->close($this->gesture($this->pass($mission, 2), 'cancel'));
        $this->assertState('cancelled', $mission);
        self::assertEquals(90, $mission['payload']['charged_credits']);
        self::assertEquals(152, $mission['payload']['absorbed_credits'], 'the last turn is on the platform');
        self::assertEquals(90, $this->missions::publicView($mission)['committed_credits'], 'nor shown more than it');
        self::assertSame('Deux offres comparées, il manque la troisième.', $this->store->answer($mission));
    }

    public function testAWorkThatTookTheLastCreditsGoesOnAsSoonAsTheWorkspaceHasMore(): void
    {
        $mission = $this->pass($this->give('Analyse toutes les ventes.'));
        $cap = (float) $mission['payload']['credit_cap'];
        $this->claude->spend($this->claude->current()['budget']);
        $this->workspace->setCreditCount(new CreditCount(100));
        $mission = $this->pass($mission);
        self::assertSame($cap + 100, (float) $mission['payload']['credit_cap'], 'what was left pays for a few more steps');
        $this->workspace->setCreditCount(new CreditCount(0));
        $this->claude->spend(100);
        $mission = $this->pass($mission);
        // Its last turn is cut short as well: nothing more to ask of it.
        $this->claude->spend(100);
        $mission = $this->pass($mission, 2);
        $this->assertState('waiting_budget', $mission);

        $this->workspace->setCreditCount(new CreditCount(500_000));
        $mission = $this->pass($mission);
        $this->assertState('running', $mission);
        // Seen again, the same pass takes nothing more.
        $grown = $mission['payload']['credit_cap'];
        self::assertSame($grown, $this->pass($mission)['payload']['credit_cap']);
    }

    public function testAWorkAskedWithTheLastCreditStartsByItselfOnceTheWorkspaceHasMore(): void
    {
        $this->workspace->setCreditCount(new CreditCount(1));
        $mission = $this->pass($this->give('Analyse toutes les ventes.'));
        $this->assertState('waiting_budget', $mission);
        self::assertTrue($this->missions::outOfCredits($mission, $this->workspace));

        $this->workspace->setCreditCount(new CreditCount(500_000));
        $mission = $this->pass($mission);
        $this->assertState('running', $mission);
        self::assertGreaterThan(200, $mission['payload']['credit_cap'], 'enough for a whole turn, not one credit more');
    }

    // ---- To redirect, to add ----------------------------------------------------------------------------------------

    public function testEachMessageKeepsItsAnswerInTheOrderTheyWereRead(): void
    {
        $mission = $this->pass($this->give('Les ventes de novembre ?'));
        $this->claude->remark('Je lis les ventes.');
        $this->claude->call([['read_sales', ['what' => 'novembre']]]);
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Ajoute octobre.']), 2);
        $this->claude->reply('Novembre : 48 200 €.');
        $this->claude->reply('Avec octobre : 90 100 €.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertSame([[false, 'Novembre : 48 200 €.'], [true, 'Ajoute octobre.'], [false, 'Avec octobre : 90 100 €.']],
            $this->store->exchange($mission), 'the first answer is not one of its notes');

        // Another Agent asked to go on from there reads all of it.
        $this->pass($this->give('Fais-en une note.', agentId: $this->newAgent('Rédacteur', 'Écrit les notes.')));
        self::assertStringContainsString("Utilisateur : Les ventes de novembre ?\n\nAgent « Portia » : Novembre : 48 200 €.\n\n"
            . "Utilisateur : Ajoute octobre.\n\nAgent « Portia » : Avec octobre : 90 100 €.\n</contexte>", $this->claude->heard()[0]);
    }

    public function testDoingItDifferentlyStopsTheTurnAndIsHeardAtOnce(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $this->claude->remark('Je prépare celui de Dupont.');
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Non, celui de Durand.', 'interrupt' => true]));

        $sent = $this->claude->received('POST', '/sessions/' . $this->claude->current()['id'] . '/events');
        self::assertSame(['user.interrupt', 'user.message'], array_column(end($sent)['events'], 'type'), 'both arrive, or neither');
        self::assertStringContainsString('Ton travail a été interrompu avant sa fin', $this->claude->heard()[1]);
        self::assertSame('running', $this->claude->current()['status']);
        $this->claude->reply('Celui de Durand est prêt.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        // What it had said when it was corrected stays: « Non, celui de… » answers it.
        self::assertSame([[false, 'Je prépare celui de Dupont.'], [true, 'Non, celui de Durand.'], [false, 'Celui de Durand est prêt.']],
            $this->store->exchange($mission));
    }

    public function testADocumentJoinedDuringTheWorkReachesTheAgent(): void
    {
        $mission = $this->pass($this->give('Prépare le devis Dupont.'));
        $terms = $this->newDocument('Conditions', 'Paiement à 30 jours');
        $source = ['type' => 'library_item', 'id' => (string) $terms->getId()];
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Avec ces conditions.', 'sources' => [$source]]));

        self::assertSame([$source], $mission['payload']['sources']);
        self::assertCount(1, $this->claude->current()['resources']);
        self::assertStringContainsString('« Conditions »', $this->claude->heard()[1]);
        self::assertStringContainsString($this->claude->current()['resources'][0]['mount_path'], $this->claude->heard()[1]);

        try {
            $this->gesture($mission, 'message', ['text' => 'Et celui-ci.',
                'sources' => [['type' => 'library_item', 'id' => '019f50c7-4ab7-713a-8f0f-5938eed88492']]]);
            self::fail('A document this person cannot open was passed on.');
        } catch (MissionException) {
            self::assertSame([$source], $this->work($mission['id'])['payload']['sources']);
            self::assertCount(2, $this->claude->heard());
        }
    }

    public function testADocumentGivenAsAnAnswerIsMountedBeforeItIsSpokenOf(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->claude->call([[MissionTools::ELICITATION, self::QUESTION]]);
        $mission = $this->pass($mission);
        $terms = $this->newDocument('Conditions', 'Remise de 12 %');
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'Tout est là-dedans.',
            'sources' => [['type' => 'library_item', 'id' => (string) $terms->getId()]]]));
        self::assertStringContainsString('qui te parvient juste après',
            $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        $this->pass($mission);
        self::assertCount(1, $this->claude->current()['resources']);
        self::assertStringEndsWith("\n\nTout est là-dedans.", $this->claude->heard()[1]);
    }

    // ---- What the Agent said of its end -----------------------------------------------------------------------------

    public function testAnAgentThatGaveUpAndIsAnsweredFinishesWell(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'gave-up', [
            'name' => MissionTools::REPORT_FAILURE, 'attempt_id' => $mission['payload']['attempt_id'], 'arguments' => [],
            'result' => ['output' => '{"status":"blocked","reason":"Il manque la remise."}', 'credits' => 0],
        ], $mission['id'], 'done');
        $this->claude->save('devis.md', '# Devis');
        $this->claude->reply('Il me manque la remise.');
        $mission = $this->pass($mission);
        self::assertArrayHasKey('claude_outputs_after', $mission['payload'], 'about to end');

        $mission = $this->pass($this->gesture($mission, 'message', ['text' => '10 %.']));
        self::assertArrayNotHasKey('claude_outputs_after', $mission['payload'], 'its next files are waited for too');
        $this->claude->reply('Prêt.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertArrayNotHasKey('failure_reason', $mission['payload']);
    }

    // ---- What the engine refuses, or takes long to read ----------------------------------------------------------

    public function testARefusalAtEachPassEndsTheWorkThoughItsSessionCanBeRead(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->gesture($mission, 'message', ['text' => 'En vert.']);
        foreach ([1, 2] as $time) {
            $this->claude->next('POST', '/events', 400);
            $mission = $this->pass($mission);
            self::assertSame($time, $mission['payload']['repeated_error']['count']);
        }
        // Heard the third time: nothing was in a row any more.
        $mission = $this->pass($mission);
        self::assertArrayNotHasKey('repeated_error', $mission['payload']);
        self::assertCount(2, $this->claude->heard());

        $this->gesture($mission, 'message', ['text' => 'Et daté.']);
        foreach ([1, 2, 3] as $_) {
            $this->claude->next('POST', '/events', 400);
            $mission = $this->pass($mission);
        }
        $this->assertState('failed', $mission);
        self::assertTrue($mission['payload']['stopped_on_repeated_error']);
        self::assertStringContainsString('refused the request several times', $mission['payload']['failure_reason']);
    }

    public function testNothingIsSentToASessionTheEngineGaveUpOn(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $this->gesture($mission, 'message', ['text' => 'En vert.']);
        $this->claude->sessions[array_key_last($this->claude->sessions)]['status'] = 'terminated';
        $mission = $this->pass($mission);
        $this->assertState('failed', $mission);
        self::assertCount(1, $this->claude->heard());
        self::assertArrayNotHasKey('repeated_error', $mission['payload']);
    }

    public function testAMessageThatWaitedBehindALongTurnIsHeard(): void
    {
        $mission = $this->pass($this->give('Prépare le devis.'));
        $mission = $this->pass($this->gesture($mission, 'message', ['text' => 'En vert.']));
        // The turn under way lasted ten minutes more; the engine takes a moment before it reads what waits.
        $said = ['at' => time() - 600] + $mission['payload']['said'];
        $mission = $this->mark($mission, ['said' => $said]);
        $this->claude->delay = 6;
        $this->claude->reply('Prêt.');
        $mission = $this->pass($mission);
        $this->assertState('running', $mission);

        $mission = $this->pass($mission, 3);
        $this->claude->reply('En vert.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertSame([[false, 'Prêt.'], [true, 'En vert.'], [false, 'En vert.']], $this->store->exchange($mission));
    }

    // ---- At any moment ----------------------------------------------------------------------------------------------

    /**
     * The person acts while the engine answers any one of the requests of a work: a tool, a question, the end.
     *
     * @testWith ["message", 0]
     *           ["message", 3]
     *           ["pause", 0]
     *           ["pause", 3]
     *           ["redirect", 0]
     *           ["redirect", 3]
     *           ["mode", 0]
     *           ["mode", 3]
     *           ["cancel", 0]
     */
    public function testAGestureAtAnyMomentIsHeardOnceAndBreaksNothing(string $gesture, int $delay): void
    {
        for ($at = 0; $at < 200; $at++) {
            $this->openBench();
            $this->claude->delay = $delay;
            $mission = $this->give('Prépare le devis.', ['authorization_mode' => AuthorizationMode::BYPASS]);
            $late = false;
            $this->claude->meanwhile($at, function () use ($gesture, $mission, &$late): void {
                try {
                    $this->gesture($mission, $gesture === 'redirect' ? 'message' : $gesture, match ($gesture) {
                        'message' => ['text' => 'En vert.'],
                        'redirect' => ['text' => 'En vert.', 'interrupt' => true],
                        'mode' => ['authorization_mode' => AuthorizationMode::AUTO],
                        default => [],
                    });
                } catch (MissionException $refused) {
                    self::assertSame('create_new_mission_for_completed_work', $refused->reason);
                    $late = true;
                }
            });
            $mission = $this->playOut($mission);

            $where = $gesture . ' at request ' . $at;
            $happened = $this->claude->happened();
            $end = $gesture === 'cancel' && $happened && !$late ? ['cancelled', 'succeeded'] : ['succeeded'];
            self::assertContains($mission['status'], $end, $where . ' ' . ($mission['payload']['error'] ?? ''));
            $troubles = array_filter($this->store->events($mission['id']),
                static fn (array $event): bool => $event['type'] === 'mission.provider_error');
            self::assertSame([], $troubles, $where);
            self::assertCount(1, $this->credits->charged, $where);
            if ($mission['status'] === 'succeeded') {
                self::assertSame([['read_sales', []]], $this->carriedOut, $where);
            }
            if (in_array($gesture, ['message', 'redirect'], true)) {
                $said = json_encode([$this->claude->heard(), $this->claude->sent('user.custom_tool_result')], JSON_UNESCAPED_UNICODE);
                self::assertSame($happened && !$late ? 1 : 0, substr_count($said, 'En vert.'), $where);
            }
            if (!$happened || $late) {
                self::assertGreaterThan(20, $at, 'the gesture went through the whole work');

                return;
            }
        }
        self::fail('The work never ends.');
    }

    /**
     * The network fails, or the answer is lost, at any one of the requests that follow the gestures.
     *
     * @testWith ["lost"]
     *           ["dropped"]
     */
    public function testACutDuringTheGesturesLosesNothingAndRepeatsNothing(string $incident): void
    {
        for ($at = 0; $at < 90; $at++) {
            $this->openBench();
            $terms = ['type' => 'library_item', 'id' => (string) $this->newDocument('Conditions', 'À 30 jours')->getId()];
            $mission = $this->pass($this->give('Prépare le devis.'));
            $this->claude->cut($at, $incident);
            $mission = $this->passUntil(fn (array $work): bool => $work['status'] === 'paused', $this->gesture($mission, 'pause'));
            foreach ([['text' => 'Avec ces conditions.', 'sources' => [$terms]], ['text' => 'En vert.', 'interrupt' => true],
                ['text' => 'Et daté.']] as $said => $message) {
                $mission = $this->passUntil(fn (): bool => count($this->claude->heard()) === $said + 2,
                    $this->gesture($mission, 'message', $message));
            }
            $this->claude->save('devis.md', '# Devis');
            $this->claude->reply('Prêt.');
            $this->claude->reply('Daté.');
            $mission = $this->toTheEnd($mission);

            $where = $incident . ' at request ' . $at;
            self::assertSame('succeeded', $mission['status'], $where);
            $heard = implode('|', array_map(static fn (string $words): string => substr($words, (int) strrpos($words, "\n") + 1),
                $this->claude->heard()));
            self::assertSame('Prépare le devis.|Avec ces conditions.|En vert.|Et daté.', $heard, $where);
            self::assertCount(1, $this->claude->current()['resources'], $where);
            self::assertCount(1, $this->credits->charged, $where);
            if (!$this->claude->happened()) {
                self::assertGreaterThan(30, $at, 'the cut went through every gesture');

                return;
            }
        }
        self::fail('The gestures never end.');
    }

    /**
     * Plays the Agent and the person to the end: a reading, a question the person answers when nothing else did, the
     * result; a pause is resumed.
     */
    private function playOut(array $mission): array
    {
        $step = 0;
        $asked = 0;
        for ($pass = 0; $pass < 60 && $mission['payload']['charged_credits'] === null; $pass++) {
            $mission = $this->later($this->pass($mission));
            if ($mission['status'] === 'paused') {
                self::assertNull($mission['payload']['charged_credits']);
                $mission = $this->gesture($this->pass($mission), 'resume');
            } elseif ($mission['status'] === 'waiting_user' && ++$asked === 2) {
                [$question] = $this->waiting($mission);
                $this->gateway->answer($question, (string) $this->person->getId(), $question['payload']['fingerprint'], ['10 %'],
                    more: [['selected' => ['Lundi']]]);
            }
            if ($this->claude->sessions === [] || $this->claude->current()['status'] !== 'running') {
                continue;
            }
            match ($step++) {
                0 => $this->claude->call([['read_sales', []]]),
                1 => $this->claude->call([[MissionTools::ELICITATION, self::QUESTION]]),
                2 => $this->claude->save('devis.md', '# Devis'),
                default => $this->claude->reply('Fait.'),
            };
        }

        return $mission;
    }

    /** What it did is unknown: its Agent looks for itself, and only the person has it done again. */
    public function testAnActionTheServerStoppedInTheMiddleOfIsNeverReplayed(): void
    {
        $project = [['create_project', ['what' => 'Ouverture Dakar']]];
        $mission = $this->pass($this->give('Crée le projet Dakar.', ['authorization_mode' => AuthorizationMode::AUTO]));
        $this->stopDuring('create_project');
        $this->claude->call($project);
        $mission = $this->pass($mission);
        self::assertCount(1, $this->carriedOut);
        $this->assertState('running', $mission);
        self::assertSame([], $this->claude->sent('user.custom_tool_result'));

        $mission = $this->pass($mission);
        self::assertCount(1, $this->carriedOut, 'never carried out a second time by itself');
        $told = $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text'];
        self::assertStringContainsString('elle a peut-être eu lieu', $told);

        // It looked, found nothing and asks again: even an Agent that decides alone waits for the person's approval.
        $this->claude->call($project);
        $mission = $this->pass($mission);
        $this->assertState('waiting_approval', $mission);
        [$asked] = $this->waiting($mission);
        self::assertSame('lost', $asked['payload']['before'], 'the card says why it comes');
        $this->decide($asked, true);
        $this->assertState('running', $this->work($mission['id']));
        $mission = $this->pass($mission);
        self::assertCount(2, $this->carriedOut);
        $this->claude->reply('Le projet est créé.');
        $this->assertState('succeeded', $this->close($mission));
    }

    public function testAReadingTheServerStoppedInTheMiddleOfStartsAgainByItself(): void
    {
        $mission = $this->pass($this->give('Combien avons-nous vendu ?'));
        $this->stopDuring('read_sales');
        $this->claude->call([['read_sales', []]]);
        $mission = $this->pass($mission, 2);
        self::assertCount(2, $this->carriedOut);
        self::assertStringContainsString('read_sales : fait', $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        $this->claude->reply('Douze pains.');
        $mission = $this->close($mission);
        $this->assertState('succeeded', $mission);
        self::assertEquals(2, $mission['payload']['tool_committed_credits'], 'set aside once, not twice');
    }

    public function testAWorkStoppedWhileAnActionWasLostStillEnds(): void
    {
        $mission = $this->pass($this->give('Crée le projet Dakar.', ['authorization_mode' => AuthorizationMode::AUTO]));
        $this->stopDuring('create_project');
        $this->claude->call([['create_project', ['what' => 'Ouverture Dakar']]]);
        $mission = $this->pass($mission);
        $this->assertState('cancelled', $this->close($this->pass($this->gesture($mission, 'cancel'))));
        self::assertCount(1, $this->carriedOut);
    }

    /** A price was set aside: the team settles it from a proof, the Agent does not wait for them to answer. */
    public function testAPaidActionThatWasLostHoldsTheAccountNotTheAnswer(): void
    {
        $mission = $this->pass($this->give('Envoie les ventes à Marc.', ['authorization_mode' => AuthorizationMode::AUTO]));
        $this->broken['send_mail'] = new \RuntimeException('connection lost');
        $this->claude->call([['send_mail', ['what' => 'Ventes']]]);
        $mission = $this->pass($mission);
        self::assertStringContainsString('elle a peut-être eu lieu', $this->claude->sent('user.custom_tool_result')[0]['content'][0]['text']);
        $this->claude->reply('Je n’ai pas pu confirmer l’envoi : regardez vos messages envoyés.');
        $mission = $this->close($mission);
        $this->assertState('reconciliation', $mission);
        self::assertSame('usage_pending', $mission['payload']['error']);

        [$lost] = $this->store->list('operation', $mission['workspace_id'], $mission['id']);
        (new OperationReconciliation($this->store))
            ->record($lost, 'done', ['output' => 'envoyé', 'credits' => 4], 'relevé', 'team', 'proof-1');
        $this->assertState('succeeded', $this->close($mission));
    }
}
