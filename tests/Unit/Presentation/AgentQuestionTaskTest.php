<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMembership, MissionToolRegistryInterface, MissionTools, OperationGateway};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{Model, Title};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Missions\MissionsRequestHandler;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessSteps, TaskNotices};
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use WorkFolder\Domain\Entities\{WorkFolderEntity, WorkFolderTaskEntity};
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\{WorkFolderTaskStatus, WorkFolderType};

/** 17/11: an Agent step of a process that lacks something asks its launcher, in a task, and goes on with the answer. */
final class AgentQuestionTaskTest extends TestCase
{
    private MissionStore $store;
    private UserEntity $owner;
    private WorkspaceEntity $workspace;
    private WorkFolderEntity $folder;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
        [$this->owner, $this->workspace] = Fixtures::userAndWorkspace();
        $this->folder = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Prospect', $this->owner);
    }

    public function testAStepQuestionBecomesOneTaskForItsLauncherThatClosesOnceAnswered(): void
    {
        [$mission, $operation] = $this->asking();
        $launcher = new UserEntity(new Email('launcher@example.test'), new FirstName('Awa'), new LastName('Diallo'));
        $given = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(function (WorkFolderTaskEntity $task) use (&$given, $tasks) { $given[(string) $task->getId()] = $task; return $tasks; });
        $tasks->method('ofId')->willReturnCallback(function ($id) use (&$given) { return $given[(string) $id]; });
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('canBeAssigned')->willReturn(true);
        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(fn ($person, callable $line): string => $line());
        $notices->expects(self::once())->method('question')->with(self::isInstanceOf(WorkFolderTaskEntity::class), 'Assistant commercial');
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees, $notices,
            $this->store, $this->createMock(EntityManagerInterface::class));
        $run = ['id' => 'run-1', 'workspace_id' => $mission['workspace_id'],
            'payload' => ['steps' => ['agent' => ['mission_id' => $mission['id'], 'status' => 'active'], 'brief' => ['status' => 'done']]]];

        $steps->agentQuestions($run, $this->folder, $launcher);
        // The step says its Agent waits (recette 08/12: the tracking said it was working).
        self::assertSame(['agent'], $steps->agentQuestions($run, $this->folder, $launcher));

        self::assertCount(1, $given, 'one task per question, whatever the passes');
        $task = array_values($given)[0];
        self::assertSame($launcher, $task->getAssignee());
        self::assertStringContainsString('Quelle est l’adresse du client ?', $task->getTitle());
        $asked = $task->getMetadata()['agent_question'];
        self::assertSame([$mission['id'], $operation['id'], 'fp-1'], [$asked['mission_id'], $asked['operation_id'], $asked['fingerprint']]);
        self::assertSame(['Je l’écris', 'Je ne la connais pas'], $asked['options']);
        self::assertSame('Quel budget ?', $asked['more_questions'][0]['question']);

        // Answered in the chat or elsewhere: the next pass closes the task.
        $operation['status'] = 'done';
        $this->store->save($operation);
        self::assertSame([], $steps->agentQuestions($run, $this->folder, $launcher));
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());
    }

    public function testOnlyTheTasksAssigneeOrTheOwnerAnswersAndTheTaskClosesWithTheAnswer(): void
    {
        [$mission, $operation] = $this->asking();
        $assignee = new UserEntity(new Email('launcher@example.test'), new FirstName('Awa'), new LastName('Diallo'));
        $stranger = new UserEntity(new Email('stranger@example.test'), new FirstName('Paul'), new LastName('Kouassi'));
        $task = new WorkFolderTaskEntity($this->folder, 'Question', new DocumentEntity($this->workspace, $this->owner, new Model(null), new Title('Question')), $this->owner);
        $task->setAssignee($assignee);
        $this->store->create(ProcessSteps::AGENT_QUESTION, $mission['workspace_id'], $mission['owner_id'], $operation['id'],
            ['task_id' => (string) $task->getId()], $mission['id'], 'active');
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('ofId')->willReturn($task);
        $tasks->method('add')->willReturnSelf();
        $handler = $this->handler($tasks);
        $answer = new \ReflectionMethod($handler, 'answer');
        $input = ['fingerprint' => 'fp-1', 'selected' => [], 'text' => '12 rue des Jardins, Abidjan', 'more' => [['selected' => ['5 000 €']]]];

        try {
            $answer->invoke($handler, $mission, $operation['id'], $this->workspace, $stranger, $input);
            self::fail('someone else cannot answer');
        } catch (MissionException) {
            self::assertSame('waiting_answer', $this->store->get($operation['id'])['status']);
        }

        $response = $answer->invoke($handler, $mission, $operation['id'], $this->workspace, $assignee, $input);
        self::assertSame('answered', json_decode((string) $response->getBody(), true)['status']);
        $answered = $this->store->get($operation['id']);
        self::assertSame('done', $answered['status']);
        self::assertStringContainsString('12 rue des Jardins', $answered['payload']['result']['output']);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());

        $again = $answer->invoke($handler, $mission, $operation['id'], $this->workspace, $assignee, $input);
        self::assertSame('closed', json_decode((string) $again->getBody(), true)['status']);
    }

    /** Verrou 1 (07/12): an action waiting for approval in a process step becomes a task its assignee decides. */
    /** Essai 17/12: the chat tells every question of the Agent and hands all the answers on, for its assignee only. */
    public function testTheChatHandsThePersonsAnswersToTheAgent(): void
    {
        [$mission, $operation] = $this->asking();
        $task = new WorkFolderTaskEntity($this->folder, 'Question', new DocumentEntity($this->workspace, $this->owner, new Model(null), new Title('Question')), $this->owner);
        $arguments = $operation['payload']['arguments'];
        $task->setAssignee($this->owner)->setMetadata(['process_name' => 'Chiffreur', 'agent_question' => [
            'mission_id' => $mission['id'], 'operation_id' => $operation['id'], 'fingerprint' => 'fp-1',
        ] + $arguments]);
        $this->store->create(ProcessSteps::AGENT_QUESTION, $mission['workspace_id'], $mission['owner_id'], $operation['id'],
            ['task_id' => (string) $task->getId()], $mission['id'], 'active');
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        foreach (['filterByWorkspace', 'filterByAssignee', 'open', 'add'] as $method) { $tasks->method($method)->willReturnSelf(); }
        $tasks->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$task]));
        $tasks->method('ofId')->willReturn($task);
        $gateway = (new \ReflectionProperty(MissionsRequestHandler::class, 'operations'))->getValue($this->handler($tasks));
        $questions = new \AgentWork\Application\AgentQuestions($tasks, $this->store, $gateway);

        self::assertSame([$task], $questions->waitingFor($this->owner, $this->folder));
        self::assertSame(['Quelle est l’adresse du client ?', 'Quel budget ?'], array_column($questions::view($task)['questions'], 'question'));
        try {
            $questions->answer($task, new UserEntity(new Email('stranger@example.test'), new FirstName('Paul'), new LastName('Kouassi')), ['x', 'y']);
            self::fail('someone else cannot answer');
        } catch (MissionException) {
            self::assertSame('waiting_answer', $this->store->get($operation['id'])['status']);
        }

        self::assertTrue($questions->answer($task, $this->owner, ['12 rue des Jardins', '10 000 €']));
        $output = $this->store->get($operation['id'])['payload']['result']['output'];
        self::assertStringContainsString('12 rue des Jardins', $output);
        self::assertSame(['10 000 €'], json_decode($output, true)['more'][0]['selected']);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());
        self::assertFalse($questions->answer($task, $this->owner, ['encore', 'encore']), 'answered once');
    }

    public function testAnApprovalAProcessStepWaitsForBecomesATaskItsAssigneeDecides(): void
    {
        $ws = (string) $this->workspace->getId();
        $mission = $this->store->create('mission', $ws, (string) $this->owner->getId(), 'process:run-2:agent:1', [
            'created_by_trigger' => 'process', 'sources' => [], 'collaborators' => [], 'context_revoked' => false,
            'configuration' => ['agent_label' => 'Assistant commercial', 'unattended' => true, 'connections' => [],
                'profile' => ['tools' => ['composio__hubspot_create_contact' => ['label' => 'HubSpot · HUBSPOT_CREATE_CONTACT']]]],
        ], status: 'waiting_approval');
        $operation = $this->store->create('operation', $ws, (string) $this->owner->getId(), $mission['id'] . ':write', [
            'name' => 'composio__hubspot_create_contact', 'fingerprint' => 'fp-2', 'approved_by' => null,
            'arguments' => ['firstname' => 'Awa', 'lastname' => 'Koné', 'company' => ['name' => 'Kinkeliba Café']],
        ], $mission['id'], 'waiting_approval');
        $launcher = new UserEntity(new Email('launcher@example.test'), new FirstName('Awa'), new LastName('Diallo'));
        $given = [];
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnCallback(function (WorkFolderTaskEntity $task) use (&$given, $tasks) { $given[(string) $task->getId()] = $task; return $tasks; });
        $tasks->method('ofId')->willReturnCallback(function ($id) use (&$given) { return $given[(string) $id]; });
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('canBeAssigned')->willReturn(true);
        $notices = $this->createMock(TaskNotices::class);
        $notices->method('within')->willReturnCallback(fn ($person, callable $line): string => $line());
        $notices->expects(self::once())->method('question');
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class), $assignees, $notices,
            $this->store, $this->createMock(EntityManagerInterface::class));
        $run = ['id' => 'run-2', 'workspace_id' => $ws, 'payload' => ['steps' => ['agent' => ['mission_id' => $mission['id'], 'status' => 'active']]]];

        $steps->agentQuestions($run, $this->folder, $launcher);
        $steps->agentQuestions($run, $this->folder, $launcher);

        self::assertCount(1, $given, 'one task per approval, whatever the passes');
        $task = array_values($given)[0];
        self::assertStringContainsString('HubSpot · Create contact', $task->getTitle());
        $asked = $task->getMetadata()['agent_question'];
        self::assertTrue($asked['approval']);
        self::assertSame([$mission['id'], $operation['id'], 'fp-2'], [$asked['mission_id'], $asked['operation_id'], $asked['fingerprint']]);
        self::assertSame(['firstname : Awa', 'lastname : Koné', 'company · name : Kinkeliba Café'], $asked['details']);

        // Someone else falls back to the usual rules; the assignee decides, and the task closes.
        $handler = $this->handler($tasks);
        $decide = new \ReflectionMethod($handler, 'decideAsAssignee');
        $stranger = new UserEntity(new Email('stranger@example.test'), new FirstName('Paul'), new LastName('Kouassi'));
        self::assertNull($decide->invoke($handler, $mission, $operation['id'], $this->workspace, $stranger, ['approve' => true, 'fingerprint' => 'fp-2']));
        self::assertSame('waiting_approval', $this->store->get($operation['id'])['status']);

        $response = $decide->invoke($handler, $mission, $operation['id'], $this->workspace, $launcher, ['approve' => true, 'fingerprint' => 'fp-2']);
        self::assertSame('approved', json_decode((string) $response->getBody(), true)['status']);
        self::assertSame('approved', $this->store->get($operation['id'])['status']);
        self::assertSame(WorkFolderTaskStatus::DONE, $task->getStatus());

        $again = $decide->invoke($handler, $mission, $operation['id'], $this->workspace, $launcher, ['approve' => true, 'fingerprint' => 'fp-2']);
        self::assertSame('closed', json_decode((string) $again->getBody(), true)['status']);
    }

    public function testAChangeInPortiaIsDescribedByTheAgentsOwnWordsAndItsBody(): void
    {
        $operation = ['payload' => ['name' => MissionTools::CONFIRM, 'arguments' => [
            'what' => 'Partager le projet Kinkeliba avec l’équipe Créax', 'method' => 'POST', 'path' => '/api/access/work_folder/1',
            'body' => ['members' => ['Fanta', 'Caris'], 'role' => 'editor'],
        ]]];

        self::assertSame('Partager le projet Kinkeliba avec l’équipe Créax', ProcessSteps::actionLabel(['payload' => ['configuration' => []]], $operation));
        self::assertSame(['members : Fanta, Caris', 'role : editor'], ProcessSteps::actionDetails($operation['payload']['arguments']));

        // An action in an app reads by what it sends: no envelope, no JSON for a nested argument.
        $lines = ProcessSteps::actionDetails(['app' => 'outlook', 'action' => 'OUTLOOK_SEND_EMAIL', 'what' => 'Envoyer le devis',
            'arguments' => ['subject' => 'Devis', 'is_html' => false, 'options' => ['save_to_sent' => true, 'tags' => [['name' => 'devis']]]]]);
        self::assertSame(['subject : Devis', 'options · save to sent : true', 'options · tags · 1 · name : devis'], $lines);
        self::assertStringNotContainsString('{', implode("\n", $lines));
    }

    public function testAProcessStepOrARoutineAsksWhateverItsModeButADryRunNever(): void
    {
        $mission = fn (string $trigger, string $mode, bool $dry = false): array => ['payload' => ['created_by_trigger' => $trigger,
            'authorization_mode' => $mode, 'configuration' => ['dry_run' => $dry]]];

        self::assertTrue(MissionTools::canAsk($mission('process', 'bypass')));
        self::assertTrue(MissionTools::canAsk($mission('0193-routine-trigger', 'bypass')));
        self::assertFalse(MissionTools::canAsk($mission('chat', 'bypass')), 'in the chat, « ignore permissions » still means never stopping');
        self::assertTrue(MissionTools::canAsk($mission('chat', 'auto')));
        self::assertFalse(MissionTools::canAsk($mission('process', 'bypass', true)), 'a dry run has no one to answer');
        self::assertFalse(MissionTools::canAsk($mission('agent_test', 'auto')));
    }

    /** @return array{0: array, 1: array} a process step's work waiting for its question's answer */
    private function asking(): array
    {
        $ws = (string) $this->workspace->getId();
        $mission = $this->store->create('mission', $ws, (string) $this->owner->getId(), 'process:run-1:agent:1', [
            'created_by_trigger' => 'process', 'sources' => [], 'collaborators' => [], 'context_revoked' => false,
            'configuration' => ['agent_label' => 'Assistant commercial', 'unattended' => true, 'connections' => []],
        ], status: 'waiting_user');
        $operation = $this->store->create('operation', $ws, (string) $this->owner->getId(), $mission['id'] . ':ask', [
            'name' => MissionTools::ELICITATION, 'fingerprint' => 'fp-1', 'arguments' => [
                'question' => 'Quelle est l’adresse du client ?', 'options' => ['Je l’écris', 'Je ne la connais pas'],
                'more_questions' => [['question' => 'Quel budget ?', 'options' => ['5 000 €', '10 000 €']]],
            ],
        ], $mission['id'], 'waiting_answer');

        return [$mission, $operation];
    }

    private function handler(WorkFolderTaskRepositoryInterface $tasks): MissionsRequestHandler
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $this->owner, WorkspaceEntity::class => $this->workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($this->store, $em, $membership));
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $this->workspace->getId()]]);
        $gateway = new OperationGateway($this->store, $this->createMock(MissionToolRegistryInterface::class), $access, $profile);
        $handler = (new \ReflectionClass(MissionsRequestHandler::class))->newInstanceWithoutConstructor();
        foreach (['store' => $this->store, 'access' => $access, 'operations' => $gateway, 'tasks' => $tasks] as $name => $value) {
            (new \ReflectionProperty($handler, $name))->setValue($handler, $value);
        }

        return $handler;
    }
}
