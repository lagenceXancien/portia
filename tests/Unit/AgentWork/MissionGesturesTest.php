<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use User\Domain\Entities\AdminRoleEntity;
use AgentWork\Application\{AgentComposition, AgentDefinitions, MissionGestures, PortiaAccess, ToolArguments};
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName, Role};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Lot 1 of « Processus par consigne » (14/11): the gestures an Agent's sheet ticks, in its work's folder. */
final class MissionGesturesTest extends TestCase
{
    public function testOnlyTheTickedGesturesAreOfferedAndOnlyWithAFolder(): void
    {
        $mission = ['payload' => ['configuration' => ['gestures' => [MissionGestures::NOTIFY, 'rm_rf', MissionGestures::GIVE]]]];

        // Its steps, whoever follows the work sees them, without a project too (24/12); an unattended one shows none.
        self::assertSame([MissionGestures::PLAN], MissionGestures::names($mission, ['library_item']));
        self::assertSame([MissionGestures::GIVE, MissionGestures::NOTIFY, MissionGestures::PLAN, MissionGestures::WAIT], MissionGestures::names($mission, ['work_folder']));
        self::assertSame([MissionGestures::PLAN], MissionGestures::names(['payload' => ['configuration' => []]], ['work_folder']));
        self::assertSame([], MissionGestures::names(['payload' => ['created_by_trigger' => 'trigger-1', 'configuration' => []]], []));
        // With no one to approve, a gesture that asks first is left out (lot 4).
        $routine = ['payload' => ['created_by_trigger' => 'trigger-1', 'configuration' => [
            'gestures' => [MissionGestures::GIVE, MissionGestures::NOTIFY], 'gestures_ask' => [MissionGestures::GIVE], 'unattended' => true,
        ]]];
        self::assertSame([MissionGestures::NOTIFY, MissionGestures::PLAN], MissionGestures::names($routine, ['work_folder']));
    }

    public function testEachGestureIsAPreauthorizedWriteWithAStrictSchema(): void
    {
        $good = [
            MissionGestures::GIVE => ['title' => 'Relancer le client', 'to' => 'Chargé de compte', 'due_days' => 3],
            MissionGestures::APPROVAL => ['subject' => 'Le devis', 'to' => 'awa@example.test'],
            MissionGestures::NOTIFY => ['to' => 'Awa Diop', 'message' => 'Le brief est prêt.'],
            MissionGestures::SUBFOLDERS => ['names' => ['Brief', 'Devis']],
        ];
        foreach (MissionGestures::NAMES as $name) {
            $tool = MissionGestures::tool($name);
            self::assertSame('gesture', $tool['handler']);
            self::assertFalse($tool['read_only']);
            self::assertTrue($tool['preauthorized']);
            self::assertSame(MissionGestures::LABELS[$name], $tool['label']);
            self::assertFalse($tool['parameters']['additionalProperties']);
            ToolArguments::validate($good[$name], $tool['parameters']);
        }
        $this->expectException(MissionException::class);
        ToolArguments::validate(['names' => []], MissionGestures::tool(MissionGestures::SUBFOLDERS)['parameters']);
    }

    public function testTheGesturesFollowTheAccessToFolders(): void
    {
        self::assertTrue((new PortiaAccess(null))->allows(MissionGestures::GIVE, []));
        self::assertFalse((new PortiaAccess(['folders' => 'read']))->allows(MissionGestures::GIVE, []));
        self::assertFalse((new PortiaAccess(['folders' => 'none']))->allows(MissionGestures::SUBFOLDERS, []));
        self::assertTrue((new PortiaAccess(['folders' => 'ask']))->asks(MissionGestures::NOTIFY, []));
        self::assertFalse((new PortiaAccess(['folders' => 'write']))->asks(MissionGestures::NOTIFY, []));
    }

    public function testTheFolderDocumentsFollowTheAccessToDocuments(): void
    {
        $name = \AgentWork\Application\MissionTools::FOLDER_DOCUMENTS;
        self::assertTrue((new PortiaAccess(['documents' => 'read']))->allows($name, []));
        self::assertFalse((new PortiaAccess(['documents' => 'none']))->allows($name, []));
    }

    public function testTheSheetKeepsOnlyKnownGesturesAndNoneByDefault(): void
    {
        [$store, $agents, $admin] = $this->agents();
        $input = ['name' => 'Prospects', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'Suis les prospects.',
            'resources' => [], 'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]), 'status' => 1];

        $none = $agents->save($admin, $input, 'agent-none');
        self::assertArrayNotHasKey('gestures', $none);

        $ticked = $agents->save($admin, $input + ['gestures' => [MissionGestures::SUBFOLDERS, 'drop_table', MissionGestures::GIVE],
            'gestures_ask' => [MissionGestures::GIVE, MissionGestures::NOTIFY], 'run_budget' => '500'], 'agent-ticked');
        self::assertSame([MissionGestures::GIVE, MissionGestures::SUBFOLDERS], $ticked['gestures']);
        // Only a ticked gesture can ask first (lot 4).
        self::assertSame([MissionGestures::GIVE], $ticked['gestures_ask']);
        self::assertEquals(500, $ticked['run_budget']);
        self::assertArrayNotHasKey('run_budget', $agents->save($admin, $input + ['run_budget' => ''], 'agent-no-cap'));

        // The actions of its connectors (14/11): only its own toolkits are kept; none chosen, all of them.
        $outlook = $agents->save($admin, $input + ['connectors' => ['outlook'], 'connector_actions' => [
            'outlook' => ['outlook_create_draft', ' OUTLOOK_GET_MESSAGE', ''], 'gmail' => ['GMAIL_SEND_EMAIL']]], 'agent-outlook');
        self::assertSame(['outlook' => ['OUTLOOK_CREATE_DRAFT', 'OUTLOOK_GET_MESSAGE']], $outlook['connector_actions']);
        self::assertArrayNotHasKey('connector_actions', $agents->save($admin, $input + ['connectors' => ['outlook']], 'agent-outlook-all'));
    }

    public function testToNamesAPersonByNameOrEmailOrEveryHolderOfAPosition(): void
    {
        [$store, $agents] = $this->agents();
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $awa = new UserEntity(new Email('awa@example.test'), new FirstName('Awa'), new LastName('Diop'));
        $omar = new UserEntity(new Email('omar@example.test'), new FirstName('Omar'), new LastName('Ba'));
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Client', $owner);
        $store->create('agent_audience', (string) $workspace->getId(), (string) $owner->getId(), 'settings', [
            'positions' => [['id' => 'p1', 'name' => 'Chargé de compte', 'description' => ''], ['id' => 'p2', 'name' => 'Direction', 'description' => '']],
            'members' => [(string) $awa->getId() => ['p1'], (string) $omar->getId() => 'p1'],
            'agents' => [],
        ]);
        $assignees = $this->createMock(TaskAssignee::class);
        $assignees->method('candidates')->willReturn([$owner, $awa, $omar]);
        $gestures = (new \ReflectionClass(MissionGestures::class))->newInstanceWithoutConstructor();
        foreach (['assignees' => $assignees, 'agents' => $agents] as $property => $value) {
            (new \ReflectionProperty(MissionGestures::class, $property))->setValue($gestures, $value);
        }
        $people = new \ReflectionMethod(MissionGestures::class, 'people');
        $names = static fn (array $found): array => array_map(static fn (UserEntity $user): string => $user->getEmail()->value, $found);

        self::assertSame(['awa@example.test'], $names($people->invoke($gestures, $folder, ' awa diop ')));
        self::assertSame(['omar@example.test'], $names($people->invoke($gestures, $folder, 'OMAR@example.test')));
        self::assertSame(['awa@example.test'], $names($people->invoke($gestures, $folder, 'chargé de compte')));
        self::assertSame(['awa@example.test', 'omar@example.test'], $names($people->invoke($gestures, $folder, 'Chargé de compte', true)));

        try {
            $people->invoke($gestures, $folder, 'Direction');
            self::fail('A position no one holds is refused.');
        } catch (MissionException $error) {
            self::assertSame('no_one_holds_position', $error->reason);
        }
        try {
            $people->invoke($gestures, $folder, 'Fatou');
            self::fail('An unknown name is refused.');
        } catch (MissionException $error) {
            self::assertSame('person_not_found', $error->reason);
            // The Agent is told whom it may name, and tries again.
            self::assertStringContainsString('Awa Diop', (string) $error->detail);
            self::assertStringContainsString('Chargé de compte', (string) $error->detail);
        }
    }

    /** @return array{0:MissionStore,1:AgentDefinitions,2:UserEntity} */
    private function agents(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$admin] = Fixtures::userAndWorkspace();
        $admin->setAdminRole(AdminRoleEntity::superAdministrator());
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('gpt-agent', $profile)];
        $store->create('runtime_profile', 'platform', (string) $admin->getId(), 'gpt-agent', ['model' => 'gpt-agent', 'profile' => $profile], status: 'published');

        return [$store, new AgentDefinitions($store, new AgentComposition(new RuntimeProfile(['models' => ['gpt-agent' => $profile]], $store), $store)), $admin];
    }
}
