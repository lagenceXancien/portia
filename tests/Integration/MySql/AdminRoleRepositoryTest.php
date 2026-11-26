<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Status;
use User\Infrastructure\Repositories\DoctrineOrm\AdminRoleRepository;

/**
 * Admin roles, lot 3: the counts behind « role in use » and « last super
 * administrator », on the migrated MySQL schema.
 */
final class AdminRoleRepositoryTest extends MySqlTestCase
{
    public function testTheAccountsOfARoleAreCountedAndListedByName(): void
    {
        $em = $this->entityManager();
        $role = new AdminRoleEntity('Support MySQL ' . bin2hex(random_bytes(3)), null, [AdminPermission::USERS_VIEW]);
        $em->persist($role);
        $this->account('zoe', $role);
        $this->account('ada', $role);
        $off = $this->account('off', $role);
        $off->setStatus(Status::INACTIVE);
        $this->account('member', null);
        $em->flush();
        $em->clear();

        $repository = new AdminRoleRepository($em);
        $reloaded = $repository->ofId($role->getId());

        self::assertSame(3, $repository->countAccounts($reloaded));
        self::assertSame(2, $repository->countActiveAccounts($reloaded), 'an inactive account does not count');
        self::assertSame(
            ['Ada', 'Off', 'Zoe'],
            array_map(static fn (UserEntity $user): string => $user->getFirstName()->value, $repository->accounts($reloaded)),
        );
        self::assertCount(1, $repository->accounts($reloaded, 1));
    }

    public function testTheSystemRoleOfTheMigrationComesFirst(): void
    {
        $repository = new AdminRoleRepository($this->entityManager());

        $all = $repository->all();

        self::assertTrue($all[0]->isSystem());
        self::assertSame(AdminRoleEntity::SYSTEM_ID, (string) $repository->systemRole()->getId());
        self::assertContains('Lecture seule', array_map(static fn (AdminRoleEntity $role): string => $role->getName(), $all));
    }

    private function account(string $name, ?AdminRoleEntity $role): UserEntity
    {
        $user = new UserEntity(
            new Email($name . '-' . bin2hex(random_bytes(3)) . '@example.test'),
            new FirstName(ucfirst($name)),
            new LastName('Test'),
        );
        $user->setAdminRole($role);
        $this->entityManager()->persist($user);

        return $user;
    }
}
