<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Import des conversations : la détection des doublons cherche un élément
 * par son identifiant externe dans l'espace du travail d'import. Le filtre
 * d'espace doit rester actif pendant la recherche ; avant la correction la
 * requête perdait sa clause mais gardait son paramètre et échouait, et
 * l'import prenait l'erreur pour « pas de doublon ».
 */
final class LibraryItemExternalIdLookupTest extends MySqlTestCase
{
    public function testAnItemIsFoundByExternalIdWithinItsWorkspaceOnly(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $other = new UserEntity(new Email('other-tests@example.test'), new FirstName('Other'), new LastName('Tester'));
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->setExternalId(new ExternalId('chatgpt:lookup-test'));
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->persist($other);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $repository = new LibraryItemRepository($entityManager);

        $found = $repository->filterByWorkspace($workspace)->ofExternalId(new ExternalId('chatgpt:lookup-test'));

        self::assertInstanceOf(ConversationEntity::class, $found);
        self::assertTrue($conversation->getId()->getValue()->equals($found->getId()->getValue()));

        $this->expectException(LibraryItemNotFoundException::class);
        $repository
            ->filterByWorkspace($other->getCurrentWorkspace() ?? $workspace)
            ->ofExternalId(new ExternalId('chatgpt:lookup-test'));
    }

    public function testTheApplicationRepositoryUsesTheSameLookup(): void
    {
        $repository = $this->service(LibraryItemRepositoryInterface::class);
        [, $workspace] = Fixtures::userAndWorkspace();

        $this->expectException(LibraryItemNotFoundException::class);
        $repository->filterByWorkspace($workspace)->ofExternalId(new ExternalId('chatgpt:absent'));
    }
}
