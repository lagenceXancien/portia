<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\WorkFolderClosureService;
use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Decision 5 of « Projets » (18/11): a folder reserved to certain people. What is shared on the project above stops
 * there: its own people and the owners above still see it, and so do its folders and creations. The decision and the
 * lists (SQL) say the same.
 */
final class ReservedFolderTest extends TestCase
{
    public function testAReservedFolderStopsWhatIsSharedAboveIt(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $awa = $this->member('awa@example.test', $workspace);
        $ben = $this->member('ben@example.test', $workspace);
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $owner);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Contrats', $owner))->setParent($project);
        $inside = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Signés', $owner))->setParent($folder);
        $document = Fixtures::document($workspace, $owner, 'Contrat')->setWorkFolder($inside);
        // Made by Ben inside the reserved folder: its owner above reaches it through what they own.
        $drafts = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brouillons', $ben))->setParent($folder);
        $service = $this->service([
            $this->grant($workspace, $project, PrincipalType::USER, $awa, AccessRole::EDITOR, $owner),
            $this->grant($workspace, $project, PrincipalType::USER, $ben, AccessRole::EDITOR, $owner),
            $this->grant($workspace, $project, PrincipalType::WORKSPACE, $workspace, AccessRole::VIEWER, $owner),
            $this->grant($workspace, $folder, PrincipalType::USER, $ben, AccessRole::VIEWER, $owner),
        ]);
        self::assertSame(AccessRole::EDITOR, $service->decide($awa, $document)->role, 'not reserved: the project reaches it');

        $folder->restrict(true);

        self::assertNull($service->decide($awa, $folder)->role);
        self::assertNull($service->decide($awa, $inside)->role, 'its folders follow');
        self::assertNull($service->decide($awa, $document)->role, 'and what they hold');
        self::assertSame(AccessRole::VIEWER, $service->decide($ben, $document)->role, 'invited to the folder itself');
        self::assertSame(AccessRole::EDITOR, $service->decide($awa, $project)->role, 'the project stays theirs');
        self::assertSame(AccessRole::MANAGER, $service->decide($owner, $drafts)->role, 'the owner above keeps it');
        self::assertNull($service->decide($awa, $drafts)->role);

        $folder->restrict(false);
        self::assertSame(AccessRole::EDITOR, $service->decide($awa, $document)->role, 'lifted: the project reaches it again');
    }

    public function testTheListsLeaveAReservedFolderOutForWhoIsNotInvited(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('CREATE TABLE work_folder_closure (workspace_id BLOB NOT NULL, ancestor_folder_id BLOB NOT NULL, '
            . 'descendant_folder_id BLOB NOT NULL, depth INTEGER NOT NULL, PRIMARY KEY(ancestor_folder_id, descendant_folder_id))');

        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = $owner->getCurrentWorkspace();
        $awa = new UserEntity(new Email('awa@example.test'), new FirstName('Awa'), new LastName('Mensah'));
        $workspace->addUser($awa);
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $owner);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Contrats', $owner))->setParent($project);
        $inside = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Signés', $owner))->setParent($folder);
        foreach ([$owner, $awa, $workspace, $project, $folder, $inside] as $entity) {
            $em->persist($entity);
        }
        $em->persist(new ResourceAccessGrantEntity($workspace, ResourceType::WORK_FOLDER, $project->getId(), PrincipalType::USER, $awa->getId(), AccessRole::EDITOR, $owner));
        $em->flush();
        $closure = new WorkFolderClosureService($em->getConnection());
        foreach ([$project, $folder, $inside] as $one) {
            $closure->register($one);
        }
        $scope = new AccessQueryScope($em->getConnection());
        $seen = fn (): array => array_map('strval', $scope->ids(ResourceType::WORK_FOLDER, $awa, $workspace));

        self::assertEqualsCanonicalizing([(string) $project->getId(), (string) $folder->getId(), (string) $inside->getId()], $seen());

        $folder->restrict(true);
        $em->flush();
        self::assertSame([(string) $project->getId()], $seen());
        // The owner, who owns what is above, still lists it all.
        self::assertCount(3, $scope->ids(ResourceType::WORK_FOLDER, $owner, $workspace));
    }

    /** @param list<ResourceAccessGrantEntity> $grants */
    private function service(array $grants): AccessDecisionService
    {
        $repository = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $repository->method('ofResource')->willReturnCallback(
            static fn (ResourceType $type, \Shared\Domain\ValueObjects\Id $id): array => array_values(array_filter(
                $grants,
                static fn (ResourceAccessGrantEntity $grant): bool => $grant->getResourceType()->canonical() === $type->canonical()
                    && $grant->getResourceId()->equals($id),
            )),
        );

        return new AccessDecisionService($repository, new AccessResourceDescriptorFactory());
    }

    private function grant(WorkspaceEntity $workspace, WorkFolderEntity $folder, PrincipalType $type, object $principal, AccessRole $role, UserEntity $actor): ResourceAccessGrantEntity
    {
        return new ResourceAccessGrantEntity($workspace, ResourceType::WORK_FOLDER, $folder->getId(), $type, $principal->getId(), $role, $actor);
    }

    private function member(string $email, WorkspaceEntity $workspace): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Access'), new LastName('Tester'));
        $workspace->addUser($user);
        $user->setCurrentWorkspace($workspace);

        return $user;
    }
}
