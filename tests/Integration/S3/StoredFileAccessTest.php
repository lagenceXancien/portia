<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use Presentation\Services\StoredFileDelivery;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;
use Tests\Support\Fixtures;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * US-072 / US-075: a stored file is delivered only to a caller who may read
 * the item it belongs to, or who holds a URL signed by the application.
 */
final class StoredFileAccessTest extends ObjectStorageTestCase
{
    private const CONTENTS = 'image générée';

    public function testOwnerIsSentToAStorageUrlThatDeliversTheFile(): void
    {
        [$owner, $key] = $this->privateImage();

        $url = $this->delivery()->storageUrl($key, [], $owner);

        self::assertIsString($url);
        $response = $this->fetch($url);
        self::assertSame(200, $response['status']);
        self::assertSame(self::CONTENTS, $response['body']);
    }

    public function testAnonymousCallerIsRefused(): void
    {
        [, $key] = $this->privateImage();

        self::assertNull($this->delivery()->storageUrl($key, [], null));
    }

    public function testUserOfAnotherWorkspaceIsRefused(): void
    {
        [, $key] = $this->privateImage();
        $stranger = $this->user('stranger@example.test');
        $this->entityManager()->persist($stranger);
        $this->entityManager()->flush();

        self::assertNull($this->delivery()->storageUrl($key, [], $stranger));
    }

    public function testColleagueReadsOnlyWhatIsSharedWithTheWorkspace(): void
    {
        [$owner, $key, $image] = $this->privateImage();
        $colleague = $this->user('colleague@example.test');
        $owner->getCurrentWorkspace()->addUser($colleague);
        $colleague->setCurrentWorkspace($owner->getCurrentWorkspace());
        $this->entityManager()->persist($colleague);
        $this->entityManager()->flush();

        self::assertNull($this->delivery()->storageUrl($key, [], $colleague), 'private item');

        // Shared the V5.1 way (ACCESS_POLICY_MODE=enforce): the visibility and
        // the workspace grant that AccessGrantManager::setWorkspaceGrant writes.
        $workspace = $owner->getCurrentWorkspace();
        $image->setVisibility(Visibility::WORKSPACE);
        $this->entityManager()->persist(new ResourceAccessGrantEntity(
            $workspace,
            ResourceType::LIBRARY_ITEM,
            $image->getId(),
            PrincipalType::WORKSPACE,
            $workspace->getId(),
            AccessRole::VIEWER,
            $owner,
        ));
        $this->entityManager()->flush();
        $this->service(AccessDecisionService::class)->invalidateCache();

        self::assertIsString($this->delivery()->storageUrl($key, [], $colleague), 'item shared with the workspace');
    }

    public function testAdministratorReadsAnyFile(): void
    {
        [, $key] = $this->privateImage();
        $adminRole = AdminRoleEntity::superAdministrator();
        $administrator = $this->user('administrator@example.test');
        $administrator->setAdminRole($adminRole);
        $this->entityManager()->persist($adminRole);
        $this->entityManager()->persist($administrator);
        $this->entityManager()->flush();

        self::assertIsString($this->delivery()->storageUrl($key, [], $administrator));
    }

    public function testSignedApplicationUrlOpensTheFileWithoutASession(): void
    {
        [, $key] = $this->privateImage();
        $url = (string) $this->cdn()->getTemporaryUrl($key, 60);

        self::assertStringStartsWith($this->cdn()->getUrl($key) . '?', $url);
        self::assertStringEndsWith('/uploads/' . $key, (string) $this->cdn()->getUrl($key));
        parse_str(substr($url, (int) strpos($url, '?') + 1), $query);

        self::assertIsString($this->delivery()->storageUrl($key, $query, null));
    }

    public function testSignatureIsRefusedOnceExpiredOrForAnotherFile(): void
    {
        [, $key] = $this->privateImage();
        [, $other] = $this->privateImage('autre.png');
        $signer = $this->service(StoredFileUrlSigner::class);

        parse_str($signer->query($key, 60, new DateTimeImmutable('-2 minutes')), $expired);
        parse_str($signer->query($key, 60), $valid);
        $forged = $valid;
        $forged[StoredFileUrlSigner::EXPIRES] = (string) ((int) $valid[StoredFileUrlSigner::EXPIRES] + 3600);

        self::assertNull($this->delivery()->storageUrl($key, $expired, null), 'expired');
        self::assertNull($this->delivery()->storageUrl($other, $valid, null), 'signed for another file');
        self::assertNull($this->delivery()->storageUrl($key, $forged, null), 'expiry extended by the caller');
        self::assertIsString($this->delivery()->storageUrl($key, $valid, null));
    }

    /** C2-05: a site asset is an image at the root of the uploads; the same orphan in a directory is refused. */
    public function testSiteAssetWithoutFileRecordIsPublic(): void
    {
        $asset = 'logo-' . $this->prefix . '.png';
        $this->cdn()->write($asset, 'logo');
        $this->forget($asset);
        $orphan = $this->store('logo.png', 'orphan');

        $url = $this->delivery()->storageUrl($asset, [], null);

        self::assertIsString($url);
        self::assertSame('logo', $this->fetch($url)['body']);
        self::assertNull($this->delivery()->storageUrl($orphan, [], null), 'an orphan in a directory is not an asset');
    }

    public function testProviderInputIsNeverPublic(): void
    {
        $key = 'provider-input/luma/' . $this->prefix . '.png';
        $this->cdn()->write($key, 'entrée fournisseur');
        $this->forget($key);

        self::assertNull($this->delivery()->storageUrl($key, [], null));

        $url = (string) $this->cdn()->getTemporaryUrl($key, 3600);
        parse_str(substr($url, (int) strpos($url, '?') + 1), $query);
        self::assertIsString($this->delivery()->storageUrl($key, $query, null));
    }

    public function testMissingFileAndRefusalGiveTheSameAnswer(): void
    {
        [$owner] = $this->privateImage();

        self::assertNull($this->delivery()->storageUrl($this->prefix . '/absent.png', [], $owner));
        self::assertNull($this->delivery()->storageUrl($this->prefix . '/absent.png', [], null));
    }

    /** @dataProvider unsafePaths */
    public function testUnsafePathIsRefused(string $path): void
    {
        $administrator = $this->user('administrator@example.test');
        $administrator->setAdminRole(AdminRoleEntity::superAdministrator());

        self::assertNull($this->delivery()->storageUrl($path, [], $administrator));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafePaths(): iterable
    {
        yield 'parent directory' => ['../private/uploads/secret.txt'];
        yield 'encoded parent directory' => ['a/%2e%2e/%2e%2e/private/uploads/secret.txt'];
        yield 'current directory' => ['./a.png'];
        yield 'backslash' => ['a\\..\\b.png'];
        yield 'null byte' => ["a.png\0.txt"];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 600)];
    }

    /** @return array{UserEntity, string, \Ai\Domain\Entities\ImageEntity} */
    private function privateImage(string $name = 'image.png'): array
    {
        $key = $this->store($name, self::CONTENTS);
        $owner = $this->user('owner-' . bin2hex(random_bytes(4)) . '@example.test');
        $image = Fixtures::image($owner->getCurrentWorkspace(), $owner, 'Image privée');
        $file = new ImageFileEntity(
            new Storage($this->cdn()->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url('https://app.example.test/uploads/' . $key),
            new Size(strlen(self::CONTENTS)),
            new Width(10),
            new Height(10),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
        $image->setOutputFile($file);

        $entityManager = $this->entityManager();
        $entityManager->persist($owner);
        $entityManager->persist($file);
        $entityManager->persist($image);
        $entityManager->flush();

        return [$owner, $key, $image];
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Integration'), new LastName('Test'));
    }

    private function delivery(): StoredFileDelivery
    {
        // Every request starts with an empty unit of work: what a previous
        // check loaded must not answer for the next one.
        $this->service(EntityManagerInterface::class)->clear();

        return $this->service(StoredFileDelivery::class);
    }
}
