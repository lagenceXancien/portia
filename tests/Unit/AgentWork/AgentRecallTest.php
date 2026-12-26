<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Application\Services\{AccessGrantManager, WorkFolderLinkGrantSynchronizer};
use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Infrastructure\Repositories\DoctrineOrm\ResourceAccessGrantRepository;
use AgentWork\Application\{AgentRecall, ConnectionGrants, MissionAccess, MissionContext, MissionInputs, MissionMembership,
    MissionTools, SavoirFaire};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\Services\Memory\{MemoryCandidateStore, MemoryQuotaService, MemoryWriteService};
use Ai\Domain\Entities\{AbstractLibraryItemEntity, MemoryEntity};
use Ai\Domain\ValueObjects\Content;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Application;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Presentation\Services\MemoryFeatureGate;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/** What an Agent remembers, kept apart by person, team and project, with the application's own queries. */
final class AgentRecallTest extends TestCase
{
    private const AGENT = '01a2a71e-0fa9-7346-b046-9e29ae740855';
    private const OTHER = '01a2a71e-0fa9-7346-b046-9e29ae740856';

    private EntityManagerInterface $manager;
    private LibraryItemRepository $items;
    private MissionAccess $works;
    private AgentRecall $recall;
    private SavoirFaire $savoirFaire;
    private UserEntity $claire;
    private UserEntity $marc;
    private WorkspaceEntity $workspace;
    /** @var array<string,?string> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (['DB_DRIVER' => 'sqlite', 'SQLITE_PATH' => ':memory:'] as $key => $value) {
            $this->before[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $value;
        }
        $container = new Container();
        (new DoctrineBootstrapper(
            new Application($container, true),
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();
        $this->manager = $container->get(EntityManagerInterface::class);
        // The tables these memories need, not the whole application's: thirty times faster.
        $tables = [];
        foreach (
            [UserEntity::class, WorkspaceEntity::class, AbstractLibraryItemEntity::class, MemoryEntity::class,
                WorkFolderEntity::class, ResourceAccessGrantEntity::class, SubscriptionEntity::class,
                PlanEntity::class] as $class
        ) {
            $tables[$class] = $this->manager->getClassMetadata($class);
            foreach ($tables[$class]->getAssociationNames() as $name) {
                $near = $tables[$class]->getAssociationTargetClass($name);
                $tables[$near] ??= $this->manager->getClassMetadata($near);
            }
        }
        (new SchemaTool($this->manager))->createSchema(array_values($tables));

        [$this->claire, $this->marc] = [$this->person('claire'), $this->person('marc')];
        $this->workspace = $this->claire->getCurrentWorkspace();
        $this->workspace->addUser($this->marc);
        $this->manager->flush();

        $this->items = new LibraryItemRepository($this->manager);
        $grants = new ResourceAccessGrantRepository($this->manager);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory());
        $membership = new MissionMembership(
            $this->manager,
            $this->createMock(WorkspaceMembershipRepositoryInterface::class),
        );
        $store = new MissionStore($this->manager->getConnection());
        $this->works = new MissionAccess(
            $this->manager,
            $access,
            $membership,
            new ConnectionGrants($store, $this->manager, $membership),
        );
        $sharing = new AccessGrantManager(
            $grants,
            $access,
            new AccessResourceDescriptorFactory(),
            $this->manager,
            new SecurityAuditTrail($this->createStub(Connection::class), 'test', [1 => str_repeat('k', 32)], 1),
            (new \ReflectionClass(WorkFolderLinkGrantSynchronizer::class))->newInstanceWithoutConstructor(),
        );
        $plan = new PlanEntity(new Title('Essai'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['memory' => ['is_enabled' => true], 'tools' => ['memory' => true]]));
        $subscription = new SubscriptionEntity($this->workspace, $plan->getSnapshot());
        $this->manager->persist($plan);
        $this->manager->persist($plan->getSnapshot());
        $this->manager->persist($subscription);
        $this->workspace->subscribe($subscription);
        $this->manager->flush();
        $gate = new MemoryFeatureGate(true);
        $chat = $this->createMock(MemoryWriteService::class);
        $chat->method('forget')->willReturnCallback(function ($user, $workspace, Id $id): bool {
            $this->items->remove($this->items->ofId($id));

            return true;
        });
        $this->recall = new AgentRecall($this->items, $this->works, $access, $sharing, $gate, $chat);
        $this->savoirFaire = new SavoirFaire($this->manager, $this->items, $access, $sharing);
    }

    protected function tearDown(): void
    {
        $this->manager->close();
        foreach ($this->before as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
    }

    public function testAPersonsMemoriesAreTheirsAndTheirAgentsAlone(): void
    {
        $this->remember($this->work($this->claire), 'Claire préfère les tableaux.');
        $chat = new MemoryEntity($this->workspace, $this->claire, new Content('Claire vit à Dakar.'));
        $this->manager->persist($chat);
        $this->manager->flush();

        self::assertSame(['Claire préfère les tableaux.', 'Claire vit à Dakar.'], $this->known($this->claire));
        self::assertSame([], $this->known($this->marc));
        // Another Agent knows what the person told the Chat, not what this one remembers.
        self::assertSame(['Claire vit à Dakar.'], $this->texts($this->work($this->claire, self::OTHER), 'person'));
        // The Chat neither reads nor counts what an Agent remembers.
        $read = iterator_to_array((new MemoryCandidateStore($this->items))->find($this->claire, $this->workspace), false);
        self::assertSame([$chat], $read);
        self::assertSame(1, (new MemoryQuotaService($this->items))->usageFor($this->claire, $this->workspace)->used);

        // Shared, the work neither reads nor writes them.
        $shared = $this->work($this->claire);
        $shared['payload']['collaborators'] = [(string) $this->marc->getId()];
        self::assertArrayNotHasKey('person', $this->recall->read($shared));
        $this->refused('memory_of_a_person_in_shared_work', fn () => $this->remember($shared, 'Claire est en congé.'));
    }

    public function testTheTeamsMemoryIsReadCorrectedAndErasedByAnyOfThem(): void
    {
        $kept = $this->remember($this->work($this->claire), 'Les devis partent en F CFA.', 'team');
        self::assertSame(['Les devis partent en F CFA.'], $this->texts($this->work($this->marc), 'team'));

        $this->remember($this->work($this->marc), 'Les devis partent en euros.', 'team', [$kept['id']]);
        self::assertSame(['Les devis partent en euros.'], $this->texts($this->work($this->claire), 'team'));

        $id = $this->recall->read($this->work($this->claire))['team'][0]['id'];
        self::assertSame(['forgotten' => 1], $this->remember($this->work($this->claire), '', 'team', [$id]));
        self::assertSame([], $this->texts($this->work($this->marc), 'team'));
    }

    public function testAProjectsMemoryStaysWithThoseWhoReadTheProject(): void
    {
        $project = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Boulangerie', $this->claire);
        $other = new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Salon', $this->claire);
        $this->manager->persist($project);
        $this->manager->persist($other);
        $this->manager->flush();

        $kept = $this->remember($this->work($this->claire, project: $project), 'Ouverture le 12 mars.', 'project');

        $inside = $this->work($this->claire, project: $project);
        self::assertSame(['Ouverture le 12 mars.'], $this->texts($inside, 'project'));
        self::assertSame([], $this->texts($this->work($this->claire, project: $other), 'project'));
        self::assertSame([], $this->texts($this->work($this->claire), 'project'));
        // Marc reads neither the project nor its memory, and cannot erase what they may not read.
        self::assertSame(['forgotten' => 0], $this->remember($this->work($this->marc), '', 'team', [$kept['id']]));
        self::assertSame(['Ouverture le 12 mars.'], $this->texts($inside, 'project'));
        $this->refused('memory_project_missing', fn () => $this->remember($this->work($this->claire), 'Non.', 'project'));
    }

    public function testASecretIsNeverRememberedAndASentenceOnlyOnce(): void
    {
        $work = $this->work($this->claire);
        $this->refused('memory_secret_forbidden', fn () => $this->remember($work, 'Le mot de passe du wifi est soleil.'));
        $first = $this->remember($work, 'Réponds en deux phrases.');

        self::assertSame($first['id'], $this->remember($work, 'Réponds en deux phrases.')['id']);
        self::assertCount(1, $this->known($this->claire));
    }

    public function testASessionHearsEachMemoryOnceAndThatItNoLongerHolds(): void
    {
        $context = new MissionContext(
            (new \ReflectionClass(MissionInputs::class))->newInstanceWithoutConstructor(),
            recall: $this->recall,
        );
        $remembered = new \ReflectionMethod(MissionContext::class, 'remembered');
        $hear = function (array &$told) use ($context, $remembered): string {
            $next = $told;
            $arguments = [$this->work($this->claire), $told, &$next];
            $said = $remembered->invokeArgs($context, $arguments);
            $told = $next;

            return $said;
        };
        $told = ['mode' => 'x'];
        $kept = $this->remember($this->work($this->claire), 'Vouvoie toujours.');

        self::assertStringContainsString('Vouvoie toujours.', $hear($told));
        self::assertSame('', $hear($told));

        // A colleague who joins later may follow the work, not write to an Agent that knows this.
        $work = $this->work($this->claire);
        $work['payload']['collaborators'] = [(string) $this->marc->getId()];
        self::assertTrue($this->works->speaks($work, (string) $this->marc->getId()));
        $work['payload']['session_told'] = $told;
        self::assertFalse($this->works->speaks($work, (string) $this->marc->getId()));

        $this->remember($this->work($this->claire), '', 'person', [$kept['id']]);
        self::assertStringContainsString('effacés depuis, à ne plus suivre : ' . $kept['id'], $hear($told));
        self::assertSame(['mode' => 'x'], $told);
    }

    public function testRememberingForOthersWaitsForThePersonsWord(): void
    {
        $tools = (new \ReflectionClass(MissionTools::class))->newInstanceWithoutConstructor();
        foreach (['recall' => $this->recall, 'access' => $this->works] as $part => $given) {
            (new \ReflectionProperty(MissionTools::class, $part))->setValue($tools, $given);
        }
        $work = $this->work($this->claire);

        self::assertTrue($tools->definition($work, MissionTools::REMEMBER)['preauthorized']);
        self::assertFalse($tools->definition($work, MissionTools::REMEMBER_TEAM)['preauthorized']);
        $tools->execute($work, MissionTools::REMEMBER_TEAM, ['scope' => 'team', 'text' => 'Fermé le lundi.'], 'operation');
        self::assertSame(['Fermé le lundi.'], $this->texts($this->work($this->marc), 'team'));

        // The trial of an Agent, from its sheet, leaves nothing behind.
        $work['payload']['created_by_trigger'] = 'agent_test';
        $this->refused('tool_not_allowed', fn () => $tools->definition($work, MissionTools::REMEMBER));
    }

    public function testASavoirFaireKeptForOneAgentIsNotToldToAnother(): void
    {
        $sheet = ['when' => 'Toujours.', 'steps' => '1. Lire.', 'shared' => true];
        $this->savoirFaire->create($this->claire, $this->workspace, $sheet + ['name' => 'Pour tous']);
        $this->savoirFaire->create($this->claire, $this->workspace, $sheet + ['name' => 'Relance', 'agent' => self::AGENT]);
        $told = function (?string $agent): array {
            $names = array_column($this->savoirFaire->readableBy($this->marc, $this->workspace, $agent), 'name');
            sort($names);

            return $names;
        };

        self::assertSame(['Pour tous', 'Relance'], $told(self::AGENT));
        self::assertSame(['Pour tous'], $told(self::OTHER));
        self::assertSame(['Pour tous', 'Relance'], $told(null));
    }

    private function person(string $name): UserEntity
    {
        $person = new UserEntity(new Email($name . '@example.test'), new FirstName($name), new LastName('Durand'));
        $this->manager->persist($person);

        return $person;
    }

    private function work(UserEntity $owner, string $agent = self::AGENT, ?WorkFolderEntity $project = null): array
    {
        return [
            'id' => '01a2a71e-0fa9-7346-b046-9e29ae740800', 'kind' => 'mission',
            'workspace_id' => (string) $this->workspace->getId(), 'owner_id' => (string) $owner->getId(),
            'payload' => [
                'created_by_trigger' => 'chat', 'conversation_id' => null,
                'sources' => $project === null ? [] : [['type' => 'work_folder', 'id' => (string) $project->getId()]],
                'configuration' => ['agent_definition_id' => $agent, 'agent_label' => 'Portia'],
            ],
        ];
    }

    private function remember(array $work, string $text, string $scope = 'person', array $replaces = []): array
    {
        return $this->recall->keep($work, $scope, $text, $replaces);
    }

    /** @return list<string> */
    private function texts(array $work, string $scope): array
    {
        return array_column($this->recall->read($work)[$scope], 'text');
    }

    /** @return list<string> */
    private function known(UserEntity $person): array
    {
        return $this->texts($this->work($person), 'person');
    }

    private function refused(string $reason, \Closure $action): void
    {
        try {
            $action();
            self::fail('Accepted: ' . $reason);
        } catch (MissionException $refusal) {
            self::assertSame($reason, $refusal->reason);
        }
    }
}
