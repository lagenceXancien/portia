<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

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
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderTaskRepository;

/** Several people on a task (Yves 24/11): the first leads, each finds it in « My tasks », finished for all. */
final class TaskSeveralPeopleTest extends TestCase
{
    public function testTheFirstLeadsAndNobodyIsTwice(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $user);
        $task = new WorkFolderTaskEntity($folder, 'Homepage', Fixtures::document($workspace, $user, 'Homepage'), $user);
        $bob = $this->person('bob@example.test');

        $task->setAssignees([$bob, $user, $bob]);

        self::assertSame($bob, $task->getAssignee());
        self::assertSame([$bob, $user], $task->getAssignees());
        self::assertTrue($task->isAssignee($user));

        $task->setAssignees([]);
        self::assertNull($task->getAssignee());
        self::assertSame([], $task->getAssignees());
    }

    public function testEachPersonFindsTheTaskInMyTasks(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $owner = $this->person('owner@example.test');
        $bob = $this->person('bob@example.test');
        $eve = $this->person('eve@example.test');
        $workspace = $owner->getCurrentWorkspace();
        foreach ([$owner, $bob, $eve, $workspace] as $entity) {
            $em->persist($entity);
        }
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $owner);
        $document = Fixtures::document($workspace, $owner, 'Homepage');
        $task = (new WorkFolderTaskEntity($folder, 'Homepage', $document, $owner))->setAssignees([$owner, $bob]);
        foreach ([$folder, $document, $task] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();

        $titles = static fn (iterable $tasks): array => array_map(
            static fn (WorkFolderTaskEntity $one): string => $one->getTitle(),
            [...$tasks],
        );
        $tasks = new WorkFolderTaskRepository($em);
        self::assertSame(['Homepage'], $titles($tasks->filterByAssignee($owner->getId())), 'the one who leads');
        self::assertSame(['Homepage'], $titles($tasks->filterByAssignee($bob->getId())), 'the one who shares it');
        self::assertSame([], $titles($tasks->filterByAssignee($eve->getId())), 'nobody else');
    }

    private function person(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Bob'), new LastName('Member'));
    }
}
