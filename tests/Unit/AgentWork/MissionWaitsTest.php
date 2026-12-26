<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{MissionGestures, MissionService, MissionWaits};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\{WorkFolderTaskStatus, WorkFolderType};

/** Lot 2 of « Processus par consigne » (14/11): an Agent waits for what it gave, then is woken with what happened. */
final class MissionWaitsTest extends TestCase
{
    private MissionStore $store;
    private MissionWaits $waits;
    /** @var array<string,WorkFolderTaskEntity> */
    private array $tasks = [];
    private WorkFolderEntity $folder;
    private array $mission;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $this->folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospect', $owner);
        $repository = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $repository->method('ofId')->willReturnCallback(fn (Id $id) => $this->tasks[(string) $id] ?? throw new \RuntimeException('none'));
        $this->waits = new MissionWaits($this->store, $repository);
        $this->mission = $this->store->create('mission', (string) $workspace->getId(), (string) $owner->getId(), 'm', [
            'created_by_trigger' => 'chat', 'configuration' => ['agent_label' => 'Prospects', 'gestures' => [MissionGestures::APPROVAL]],
        ], status: 'running');
        foreach (['Le devis' => 'approval', 'Le brief' => null] as $title => $kind) {
            $task = new WorkFolderTaskEntity($this->folder, $title, Fixtures::document($workspace, $owner, $title), $owner);
            $task->setMetadata(['agent_mission' => $this->mission['id']] + ($kind ? ['process_kind' => $kind] : []));
            $this->tasks[(string) $task->getId()] = $task;
        }
    }

    public function testTheWaitIsOfferedWithTheGesturesOfAWorkSomeoneLaunched(): void
    {
        self::assertContains(MissionGestures::WAIT, MissionGestures::names($this->mission, ['work_folder']));
        $routine = $this->mission;
        $routine['payload']['created_by_trigger'] = 'trigger-1';
        self::assertNotContains(MissionGestures::WAIT, MissionGestures::names($routine, ['work_folder']));
        $none = $this->mission;
        $none['payload']['configuration']['gestures'] = [];
        self::assertNotContains(MissionGestures::WAIT, MissionGestures::names($none, ['work_folder']));
    }

    public function testItWaitsOnlyForItsOwnTasksAndIsDueOnceTheyAreAllClosed(): void
    {
        [$devis, $brief] = array_keys($this->tasks);
        $this->refused(fn () => $this->waits->wait($this->mission, [], $this->folder), 'wait_needs_something');
        $this->refused(fn () => $this->waits->wait($this->mission, ['task_ids' => ['01a1d99c-0000-7000-8000-000000000000']], $this->folder), 'wait_unknown_task');

        $told = $this->waits->wait($this->mission, ['task_ids' => [$devis, $brief], 'note' => 'La validation du devis'], $this->folder);
        self::assertSame(['Le devis', 'Le brief'], $told['waiting_for']);
        self::assertSame([], $this->store->due(MissionWaits::KIND));
        self::assertSame('La validation du devis', $this->activeWaits()[0]['note']);

        $this->tasks[$devis]->setStatus(WorkFolderTaskStatus::CANCELLED)->setMetadata($this->tasks[$devis]->getMetadata() + ['process_reason' => 'Trop cher', 'process_by' => 'Awa Diop']);
        $this->waits->taskChanged($this->tasks[$devis]);
        self::assertSame([], $this->store->due(MissionWaits::KIND), 'one task of two closed: still waiting');

        $this->tasks[$brief]->setStatus(WorkFolderTaskStatus::DONE);
        $this->waits->taskChanged($this->tasks[$brief]);
        $due = $this->store->due(MissionWaits::KIND);
        self::assertCount(1, $due);

        $report = $this->waits->report($due[0]);
        self::assertStringContainsString('« Le devis » : refusée par Awa Diop — raison : Trop cher.', $report);
        self::assertStringContainsString('« Le brief » : faite.', $report);
        self::assertStringNotContainsString('délai', $report);
    }

    public function testANewWaitReplacesTheLastAndADateAloneSaysTheDelayPassed(): void
    {
        $this->waits->wait($this->mission, ['days' => 2], $this->folder);
        $this->waits->wait($this->mission, ['days' => 3, 'note' => 'Relancer'], $this->folder);
        $shown = $this->activeWaits();
        self::assertCount(1, $shown);
        self::assertSame('Relancer', $shown[0]['note']);
        self::assertEqualsWithDelta(time() + 3 * 86400, (int) $shown[0]['until_at'], 5);
        $wait = $this->store->list(MissionWaits::KIND, $this->mission['workspace_id'])[0];
        self::assertStringContainsString('Le délai que tu avais fixé est passé.', $this->waits->report($wait));
    }

    public function testARunCountsWhatItSpentAgainstItsCap(): void
    {
        self::assertSame(['used' => 0.0, 'cap' => MissionWaits::RUN_BUDGET], MissionWaits::budget($this->mission));
        $spent = $this->mission;
        $spent['payload']['charged_credits'] = 66;
        $spent['payload']['configuration']['run_budget'] = 50.0;
        self::assertSame(['used' => 66.0, 'cap' => 50.0], MissionWaits::budget($spent));
        // While it runs again, what it spent before still counts.
        $running = $this->mission;
        $running['payload']['charged_credits'] = null;
        $running['payload']['charged_base'] = 33;
        self::assertSame(33.0, MissionWaits::budget($running)['used']);
    }

    public function testATaskAnsweredGivesTheAgentTheAnswerAndANewWorkReplacesTheOldWait(): void
    {
        [$devis, $brief] = array_keys($this->tasks);
        $this->waits->wait($this->mission, ['days' => 7, 'note' => 'Relance'], $this->folder);

        // The next chat message is a new work of the same Agent on the same folder: its wait replaces the old one.
        $next = $this->store->create('mission', $this->mission['workspace_id'], $this->mission['owner_id'], 'm2', $this->mission['payload'], status: 'running');
        $this->tasks[$brief]->setMetadata(['agent_mission' => $next['id']]);
        $this->waits->wait($next, ['task_ids' => [$brief], 'note' => 'Lead reco'], $this->folder);
        self::assertSame(['Lead reco'], array_column($this->activeWaits(), 'note'));

        $this->tasks[$brief]->setStatus(WorkFolderTaskStatus::DONE)->setMetadata(['agent_mission' => $next['id'], 'process_reason' => 'Fanny Taffaneau', 'process_by' => 'Yves Sieni']);
        $this->waits->taskChanged($this->tasks[$brief]);
        self::assertStringContainsString('« Le brief » : faite par Yves Sieni — réponse : Fanny Taffaneau.', $this->waits->report($this->store->due(MissionWaits::KIND)[0]));
    }

    public function testARoutineRunCannotWait(): void
    {
        $routine = $this->mission;
        $routine['payload']['created_by_trigger'] = 'trigger-1';
        $this->refused(fn () => $this->waits->wait($routine, ['days' => 1], $this->folder), 'wait_not_available');
    }

    public function testTheWokenAgentReadsWhatHappenedNotARemarkOfThePerson(): void
    {
        $message = MissionService::resumeMessage('Suis le prospect.', 'Ton attente est terminée.', true, false, true);
        self::assertStringContainsString('Ton attente est terminée.', $message);
        self::assertStringNotContainsString('Précision de la personne', $message);
        self::assertStringContainsString('Précision de la personne', MissionService::resumeMessage('Brief', 'Plus court', true, false));
    }

    private function refused(callable $call, string $reason): void
    {
        try {
            $call();
            self::fail('Expected ' . $reason);
        } catch (MissionException $error) {
            self::assertSame($reason, $error->reason);
        }
    }

    /** What the Agents wait for, as kept (the project's panel that showed them left with lot 11.4 of « Projets »). */
    private function activeWaits(): array
    {
        $active = array_filter($this->store->list(MissionWaits::KIND, $this->mission['workspace_id']), static fn (array $wait): bool => $wait['status'] === 'active');

        return array_values(array_map(static fn (array $wait): array => $wait['payload'], $active));
    }
}
