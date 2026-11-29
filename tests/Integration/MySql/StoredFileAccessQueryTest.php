<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use Presentation\AccessControls\StoredFileAccessControl;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Infrastructure\Repositories\DoctrineOrm\AdminRoleRepository;

/**
 * US-072: the queries that find who may read a stored file run on the
 * production database engine, with binary identifiers.
 */
final class StoredFileAccessQueryTest extends MySqlTestCase
{
    private const KEY = 'espace/utilisateur/image-integration.png';

    public function testFileIsReadableThroughTheItemThatReferencesIt(): void
    {
        [$owner] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($owner->getCurrentWorkspace(), $owner, 'Image privée');
        $file = new ImageFileEntity(
            new Storage('s3'),
            new ObjectKey(self::KEY),
            new Url('https://app.example.test/uploads/' . self::KEY),
            new Size(70),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
        $image->setOutputFile($file);
        $stranger = new UserEntity(new Email('stranger@example.test'), new FirstName('Other'), new LastName('User'));
        $entityManager = $this->entityManager();
        $administrator = new UserEntity(new Email('admin@example.test'), new FirstName('Admin'), new LastName('User'));
        $administrator->setAdminRole((new AdminRoleRepository($entityManager))->systemRole());

        foreach ([$owner, $stranger, $administrator, $file, $image] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $access = $this->service(StoredFileAccessControl::class);

        self::assertTrue($access->canRead($this->reloaded($owner), self::KEY), 'owner');
        self::assertTrue($access->canRead($this->reloaded($owner), '/' . self::KEY), 'key with a leading slash');
        self::assertFalse($access->canRead(null, self::KEY), 'anonymous');
        self::assertFalse($access->canRead($this->reloaded($stranger), self::KEY), 'user of another workspace');
        self::assertTrue($access->canRead($this->reloaded($administrator), self::KEY), 'administrator');
    }

    /** C2-32: a public presentation serves only the files of its own workspace. */
    public function testFileBelongsToTheWorkspaceOfTheItemThatReferencesIt(): void
    {
        [$owner] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($owner->getCurrentWorkspace(), $owner, 'Image publiée');
        $file = new ImageFileEntity(
            new Storage('s3'),
            new ObjectKey(self::KEY),
            new Url('https://app.example.test/uploads/' . self::KEY),
            new Size(70),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
        $image->setOutputFile($file);
        $stranger = new UserEntity(new Email('stranger@example.test'), new FirstName('Other'), new LastName('User'));

        $entityManager = $this->entityManager();
        foreach ([$owner, $stranger, $file, $image] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        $access = $this->service(StoredFileAccessControl::class);
        $own = $owner->getCurrentWorkspace()->getId();
        $other = $stranger->getCurrentWorkspace()->getId();

        self::assertTrue($access->isOwnedByWorkspace($own, self::KEY), 'own workspace');
        self::assertTrue($access->isOwnedByWorkspace($own, '/' . self::KEY), 'leading slash');
        self::assertFalse($access->isOwnedByWorkspace($other, self::KEY), 'other workspace');
        self::assertFalse($access->isOwnedByWorkspace($own, 'logo-du-site.png'), 'no record');
    }

    /** C2-05: without a file record, only a site asset at the root of the storage is public. */
    public function testObjectWithoutFileRecordIsRefusedUnlessItIsASiteAsset(): void
    {
        $access = $this->service(StoredFileAccessControl::class);
        [$owner] = Fixtures::userAndWorkspace();

        self::assertTrue($access->canRead(null, 'logo-du-site.png'));
        self::assertTrue($access->canRead(null, '/0192f3a4-7c1e-7b8a-9d2e-5f6a7b8c9d0e.webp'));
        self::assertFalse($access->canRead(null, 'provider-input/luma/entree.png'));
        self::assertFalse($access->canRead(null, '/provider-input/luma/entree.png'));
        self::assertFalse($access->canRead(null, 'espace/orphelin.pdf'), 'orphan in a directory');
        self::assertFalse($access->canRead(null, 'orphelin.pdf'), 'orphan at the root, not an image');
        self::assertFalse($access->canRead($owner, 'espace/orphelin.png'), 'orphan for a logged-in user');
    }

    /** The access control works with the entities of the application. */
    private function reloaded(UserEntity $user): UserEntity
    {
        $manager = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $manager->clear();

        return $manager->find(UserEntity::class, $user->getId());
    }
}
