<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentDefinitions, AgentInitiative, AgentReminders, AgentSchedules, MissionService};
use AgentWork\Application\{MissionTriggers, ReminderNotices};
use AgentWork\Domain\{AuthorizationMode, MissionException};
use AgentWork\Infrastructure\Chat\WorkflowThread;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\EntrustWorkFolderTaskRequestHandler;
use Presentation\RequestHandlers\App\AgentView;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Validation\Validator;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Somnambulist\Components\Validation\Factory;
use Tests\Support\AgentBench;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What an Agent sets going besides its work: a reminder, a Routine it proposes, a work for another Agent. */
final class AgentInitiativeTest extends TestCase
{
    use AgentBench;

    private WorkflowThread&MockObject $threads;
    private AgentReminders $reminders;
    private AgentInitiative $initiative;

    protected function setUp(): void
    {
        $this->openBench();
        $this->threads = $this->createMock(WorkflowThread::class);
        $this->threads->method('isOf')->willReturn(true);
        $this->reminders = new AgentReminders($this->store);
        $services = [
            AgentDefinitions::class => $this->definitions,
            MissionService::class => $this->missions,
            WorkflowThread::class => $this->threads,
            AgentSchedules::class => new AgentSchedules(
                $this->store,
                $this->access,
                $this->definitions,
                new MissionTriggers($this->store, $this->missions, $this->access),
            ),
        ];
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);
        $this->initiative = new AgentInitiative($this->store, $this->access, $this->reminders, $container);
    }

    public function testAReminderIsSaidAtItsHourOnceThenAgainWhenItRepeats(): void
    {
        $mission = $this->mission();
        $asked = ['text' => 'Appeler Awa', 'at' => gmdate('Y-m-d\TH:i', time() + 3600)];
        $made = $this->initiative->run($mission, AgentInitiative::REMIND, $asked, 'op-1');
        self::assertSame(['pending', 'Appeler Awa'], [$made['status'], $made['text']]);
        self::assertNotEmpty($made['for'], 'the Agent is told whom it reminds');
        $again = $this->initiative->run($mission, AgentInitiative::REMIND, $asked, 'op-1');
        self::assertSame($made['id'], $again['id'], 'the same action keeps the same reminder');
        $daily = $this->initiative->run($mission, AgentInitiative::REMIND, ['repeat' => 'day'] + $asked, 'op-2');
        self::assertCount(2, $this->initiative->run($mission, AgentInitiative::REMIND, [], 'op-3')['reminders']);

        $this->threads->expects(self::exactly(3))->method('note');
        $this->notices()->dispatch();
        foreach ([$made['id'], $daily['id']] as $id) {
            $this->isDue($id);
        }
        $this->notices()->dispatch();
        $this->notices()->dispatch();
        self::assertSame('done', $this->store->get($made['id'])['status']);
        self::assertGreaterThan(time() + 60, $this->store->get($daily['id'])['next_at'], 'tomorrow, not a minute later');
        $this->isDue($daily['id']);
        $this->notices()->dispatch();

        $gone = $this->initiative->run($mission, AgentInitiative::REMIND, ['cancel' => $daily['id']], 'op-4');
        self::assertSame('cancelled', $gone['status']);
        self::assertSame([], $this->reminders->of($mission['workspace_id'], $mission['owner_id']));
    }

    public function testATaskIsHandedToOneAgentAtATimeAndARefusalLeavesNoConversation(): void
    {
        $folder = $this->newProject('Boulangerie', $this->person);
        $task = new WorkFolderTaskEntity(
            $folder,
            'Rédiger l’annonce',
            $this->newDocument('Rédiger l’annonce', 'Une annonce courte.'),
            $this->person,
        );
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        $opened = $takenBack = [];
        $this->threads->method('ask')->willReturnCallback(function () use (&$opened): string {
            return $opened[] = (string) $this->newConversation()->getId();
        });
        $this->threads->method('takeBack')->willReturnCallback(static function (string $id) use (&$takenBack): void {
            $takenBack[] = $id;
        });
        $route = new EntrustWorkFolderTaskRequestHandler(
            new Validator(new Factory()),
            $tasks,
            $this->initiative,
            $this->threads,
            $this->store,
        );
        $hand = function (UserEntity $by, float $cap) use ($route, $task): int {
            $request = (new ServerRequest())->withParsedBody((object) [
                'agent_id' => $this->agentId,
                'credit_cap' => $cap,
            ])->withAttribute('id', (string) $task->getId())
                ->withAttribute(UserEntity::class, $by)->withAttribute(WorkspaceEntity::class, $this->workspace);

            return $route->handle($request)->getStatusCode();
        };

        self::assertSame(402, $hand($this->person, 9_000_000), 'more than the workspace has');
        self::assertSame($opened, $takenBack, 'refused: nothing stays behind');
        self::assertArrayNotHasKey('entrusted', $task->getMetadata() ?? []);

        self::assertSame(200, $hand($this->person, 400));
        $kept = $task->getMetadata()['entrusted'];
        self::assertSame($opened[1], $kept['conversation_id']);
        self::assertSame(400.0, (float) $this->work($kept['mission_id'])['payload']['credit_cap']);
        self::assertSame(409, $hand($this->person, 400), 'one Agent at a time');
        self::assertCount(2, $opened);
        self::assertSame($kept, $task->getMetadata()['entrusted']);

        $this->expectException(HttpException::class);
        $hand(Fixtures::userAndWorkspace()[0], 400);
    }

    /** In one's own space the page asked for the Agents « of the workspace », a question refused there (25/12). */
    public function testAnAgentsPageOpensInAPersonalSpaceAndOnlyForAnAgentOneIsOffered(): void
    {
        self::assertFalse($this->workspace->isShared());
        $page = new AgentView($this->definitions, $this->runtime);
        $asked = (new ServerRequest())->withAttribute(UserEntity::class, $this->person)
            ->withAttribute(WorkspaceEntity::class, $this->workspace);
        self::assertSame(200, $page->handle($asked->withAttribute('agentId', $this->agentId))->getStatusCode());
        self::assertSame(302, $page->handle($asked->withAttribute('agentId', 'unknown'))->getStatusCode());
    }

    public function testAReminderWithoutAUsableHourIsRefused(): void
    {
        $mission = $this->mission();
        $refused = [];
        foreach (['2020-01-01T09:00', '2027-02-31T09:00', 'demain'] as $at) {
            try {
                $this->initiative->run($mission, AgentInitiative::REMIND, ['text' => 'Appeler', 'at' => $at], 'op');
            } catch (MissionException $error) {
                $refused[$at] = $error->reason;
            }
        }
        self::assertSame([
            '2020-01-01T09:00' => 'reminder_time_passed',
            '2027-02-31T09:00' => 'invalid_reminder_time',
            'demain' => 'invalid_reminder_time',
        ], $refused);
    }

    public function testARoutineProposedByTheAgentRunsOnlyOnceThePersonTurnsItOn(): void
    {
        $this->agentId = $this->newAgent('Veille', 'Suit le marché.', [
            'automation' => ['enabled' => true, 'max_credits' => 500],
            'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::BYPASS],
        ]);
        $mission = $this->mission();
        $at = gmdate('Y-m-d\T09:00', time() + 2 * 86400);
        $made = $this->initiative->run($mission, AgentInitiative::ROUTINE, [
            'task' => 'Résume les prix de la farine.', 'label' => 'Prix de la farine', 'every' => 'once',
            'first_run' => $at, 'budget_credits' => 300,
        ], 'op-1');
        self::assertSame(['awaiting_confirmation', 'Veille', 'once'], [$made['status'], $made['agent'], $made['every']]);
        self::assertSame(['until'], $made['defaults'], 'its budget was given, its end was not');
        $workspace = $mission['workspace_id'];
        self::assertSame([], iterator_to_array($this->store->all('trigger', $workspace), false), 'nothing runs yet');

        $schedules = $this->container()->accept($made['schedule_id'], $this->workspace, $this->person, 'UTC');
        $trigger = $this->store->get($schedules['automation']['id']);
        self::assertTrue($trigger['payload']['once']);
        self::assertSame(strtotime($at . ' UTC'), $trigger['next_at']);
        self::assertSame(300.0, (float) $trigger['payload']['mission']['credit_cap']);
    }

    public function testAWorkIsHandedToAnotherAgentWithItsBudgetAndNeverPassedOnAgain(): void
    {
        $other = $this->newAgent('Juriste', 'Relit les contrats.');
        $mission = $this->mission();
        self::assertTrue(
            AuthorizationMode::requiresApproval(AuthorizationMode::BYPASS, AgentInitiative::tool(AgentInitiative::ENTRUST)),
            'a work spends: the person decides, whatever the mode',
        );
        self::assertStringContainsString('- Juriste : Relit les contrats.', $this->initiative->colleagues($mission));

        $this->threads->expects(self::once())->method('agentCard')->with(
            $mission['payload']['conversation_id'],
            self::anything(),
            'Juriste',
            'Relis le bail.',
            $other,
        );
        $order = ['agent' => '« juriste »', 'task' => 'Relis le bail.', 'budget_credits' => 250];
        $started = $this->initiative->run($mission, AgentInitiative::ENTRUST, $order, 'op-1');
        $again = $this->initiative->run($mission, AgentInitiative::ENTRUST, $order, 'op-1');
        self::assertSame($started, $again, 'one work, one card');

        $work = $this->work($started['mission_id'])['payload'];
        self::assertSame($other, $work['configuration']['agent_definition_id']);
        self::assertSame([250.0, false], [(float) $work['credit_cap'], $work['auto_budget']]);
        self::assertStringStartsWith('Relis le bail.', $work['prompt']);
        self::assertNotContains(AgentInitiative::ENTRUST, AgentInitiative::offered(['payload' => $work]));

        try {
            $this->initiative->run($mission, AgentInitiative::ENTRUST, ['agent' => 'Notaire'] + $order, 'op-2');
            self::fail('No such Agent here.');
        } catch (MissionException $error) {
            self::assertSame('Agents disponibles : Juriste.', $error->detail);
        }

        $this->initiative->check($mission, AgentInitiative::ENTRUST, $order);
        $impossible = ['agent_not_available' => ['agent' => 'Notaire'] + $order,
            'credit_cap_exceeds_balance' => ['budget_credits' => 9_000_000] + $order];
        foreach ($impossible as $reason => $asked) {
            try {
                $this->initiative->check($mission, AgentInitiative::ENTRUST, $asked);
                self::fail('Nobody is asked to allow what cannot happen.');
            } catch (MissionException $error) {
                self::assertSame($reason, $error->reason);
            }
        }
    }

    private function mission(): array
    {
        return $this->give('Bonjour');
    }

    private function container(): AgentSchedules
    {
        $triggers = new MissionTriggers($this->store, $this->missions, $this->access);

        return new AgentSchedules($this->store, $this->access, $this->definitions, $triggers);
    }

    private function isDue(string $id): void
    {
        $row = $this->store->get($id);
        $row['next_at'] = time() - 5;
        $this->store->save($row);
    }

    private function notices(): ReminderNotices
    {
        $locales = $this->createMock(LocaleTranslator::class);
        $locales->method('within')->willReturnCallback(static fn ($language, callable $line): string => (string) $line());

        return new ReminderNotices(
            $this->store,
            $this->access,
            // A bell that fails: the conversation is told all the same.
            (new \ReflectionClass(Notifications::class))->newInstanceWithoutConstructor(),
            $this->createMock(EmailService::class),
            new CanonicalPublicUrl('example.test'),
            $locales,
            $this->threads,
        );
    }

    public function testStoppingEverythingEndsOnesOwnWorksAndForTheOwnerThoseOfAllWithTheRoutines(): void
    {
        $mine = $this->pass($this->give('Cherche le prix de la farine.'));
        $space = $mine['workspace_id'];
        $colleague = (string) $this->newColleague('Zoe')->getId();
        $theirs = $this->store->create('mission', $space, $colleague, 'theirs', $mine['payload'], null, 'running');
        $over = $this->store->create('mission', $space, $colleague, 'over', $mine['payload'], null, 'succeeded');
        $routine = $this->store->create('trigger', $space, $colleague, 'monday', ['type' => 'schedule'], null, 'active');
        $isStopping = fn (array $work): bool => !empty($this->work($work['id'])['payload']['cancel_requested']);

        self::assertSame(['works' => 1], $this->missions->stopOwn($this->person->getCurrentWorkspace(), $this->person));
        self::assertTrue($isStopping($mine));
        self::assertFalse($isStopping($theirs), 'someone else’s work goes on');
        self::assertSame('active', $this->store->get($routine['id'])['status']);

        $stopped = $this->missions->stopWorkspace($this->person->getCurrentWorkspace(), $this->person);
        self::assertSame(['works' => 1, 'routines' => 1], $stopped, 'the one already stopping is not counted twice');
        self::assertTrue($isStopping($theirs));
        self::assertFalse($isStopping($over));
        self::assertSame('disabled', $this->store->get($routine['id'])['status']);
        $this->assertState('cancelled', $this->toTheEnd($mine));
    }
}
