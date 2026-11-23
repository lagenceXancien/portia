<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderRepository;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * On SQLite a binary id sent as text matches nothing: every folder list came
 * back empty (23/10). The ids now travel as binary and a page is one query.
 */
final class SqliteListsTest extends TestCase
{
    private static function em(): EntityManager
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return $em;
    }

    /** Lot 5 of « Projets »: a folder shared alone shows with the projects; one under a project seen stays inside it. */
    public function testTheTopOfWhatOneSeesIsAFolderSharedAloneOrAProject(): void
    {
        $em = self::em();
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = $owner->getCurrentWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $owner);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Visuels', $owner))->setParent($project);
        $em->persist($owner);
        $em->persist($workspace);
        $em->persist($project);
        $em->persist($folder);
        $em->flush();
        $em->clear();

        $names = static function (array $seen) use ($em, $workspace): array {
            $list = (new WorkFolderRepository($em))
                ->filterByWorkspace($em->find(WorkspaceEntity::class, $workspace->getId()))
                ->filterById($seen)
                ->filterVisibleRoots($seen)
                ->sortByName(SortDirection::ASC);

            return array_map(static fn (WorkFolderEntity $f): string => $f->getName(), iterator_to_array($list, false));
        };

        self::assertSame(['Visuels'], $names([$folder->getId()]));
        self::assertSame(['Promo'], $names([$project->getId(), $folder->getId()]));
    }

    public function testAFolderListOnSqliteFindsItsFoldersPageByPage(): void
    {
        $em = self::em();

        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = $owner->getCurrentWorkspace();
        $em->persist($owner);
        $em->persist($workspace);
        $em->persist(new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Acme', $owner));
        $em->persist(new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Beta', $owner));
        $em->flush();
        $em->clear();

        $folders = (new WorkFolderRepository($em))
            ->filterByWorkspace($em->find(WorkspaceEntity::class, $workspace->getId()))
            ->filterNotTrashed()
            ->filterRoot()
            ->sortByName(SortDirection::ASC)
            ->setMaxResults(new MaxResults(1));

        self::assertSame(['Acme'], array_map(
            static fn (WorkFolderEntity $folder): string => $folder->getName(),
            iterator_to_array($folders, false),
        ));

        // The trash (18/11): it came back empty, « deleted » on top of the default « not deleted ».
        // It lists this workspace's deleted folders only, not another's.
        $other = new UserEntity(new Email('other@example.test'), new FirstName('Bob'), new LastName('Other'));
        $em->persist($other);
        $em->persist($other->getCurrentWorkspace());
        $gone = new WorkFolderEntity($em->find(WorkspaceEntity::class, $workspace->getId()), WorkFolderType::PROJECT, 'Gone', $em->find(UserEntity::class, $owner->getId()));
        $elsewhere = new WorkFolderEntity($other->getCurrentWorkspace(), WorkFolderType::PROJECT, 'Elsewhere', $other);
        $em->persist($gone->trash($em->find(UserEntity::class, $owner->getId())));
        $em->persist($elsewhere->trash($other));
        $em->flush();
        $em->clear();

        $trash = (new WorkFolderRepository($em))
            ->filterByWorkspace($em->find(WorkspaceEntity::class, $workspace->getId()))
            ->filterTrashed();
        self::assertSame(['Gone'], array_map(
            static fn (WorkFolderEntity $folder): string => $folder->getName(),
            iterator_to_array($trash, false),
        ));
    }
}
