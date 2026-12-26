<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ConversationResource;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

/**
 * « N créations sans projet » counted the conversation the Editor opens beside a text, and the notes, which no list
 * shows (18/11): only creations are counted and listed now. The query runs on a real database.
 */
final class OnlyCreationsTest extends TestCase
{
    public function testANoteAndAConversationWithoutMessageAreNotCreations(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Plan');
        $empty = Fixtures::conversation($workspace, $user);
        $talked = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($talked, $user, 'Hello');
        $note = new MemoryEntity($workspace, $user, new Content('Remember the tone'));

        $em = $this->database();
        foreach ([$user, $workspace, $document, $empty, $talked, $message, $note] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $ids = static fn (iterable $items): array => array_map(static fn ($item): string => (string) $item->getId(), iterator_to_array($items, false));
        $expected = [(string) $document->getId(), (string) $talked->getId()];

        self::assertEqualsCanonicalizing($expected, $ids((new LibraryItemRepository($em))->onlyCreations()));
        self::assertSame(2, (new LibraryItemRepository($em))->onlyCreations()->count());
        // With a kind asked too (« documents », « conversations »…), the query still holds.
        self::assertSame([(string) $document->getId()], $ids((new LibraryItemRepository($em))->filterByType(ItemType::DOCUMENT)->onlyCreations()));
        self::assertSame([(string) $talked->getId()], $ids((new LibraryItemRepository($em))->filterByType(ItemType::CONVERSATION)->onlyCreations()));
        self::assertSame(0, (new LibraryItemRepository($em))->filterByType(ItemType::MEMORY)->onlyCreations()->count());
        $memory = new InMemoryLibraryItemRepository();
        foreach ([$document, $empty, $talked, $note] as $item) {
            $memory->add($item);
        }
        self::assertEqualsCanonicalizing($expected, $ids($memory->onlyCreations()));
    }

    public function testAConversationIsFoundByWhatWasSaidInIt(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = Fixtures::document($workspace, $user, 'Plan');
        $talked = Fixtures::conversation($workspace, $user);
        $other = Fixtures::conversation($workspace, $user);

        $em = $this->database();
        $said = [Fixtures::userMessage($talked, $user, 'Le devis des Dupont est à 1 200 euros'), Fixtures::userMessage($other, $user, 'Hello')];
        foreach ([$user, $workspace, $document, $talked, $other, ...$said] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $found = static fn (LibraryItemRepository $items): array => array_map(static fn ($item): string => (string) $item->getId(), iterator_to_array($items, false));
        $items = new LibraryItemRepository($em);
        self::assertSame([(string) $talked->getId()], $found($items->search('devis des dupont')->onlyCreations()));
        self::assertSame([(string) $talked->getId()], $found($items->search('devis des dupont')->filterByType(ItemType::CONVERSATION)));
        self::assertSame([], $found($items->search('devis des dupont')->filterByType(ItemType::DOCUMENT)));
        self::assertSame([(string) $document->getId()], $found($items->search('plan')));

        // The search says where: its title alone would not tell why it is there.
        $shown = static fn (string $searched): array => (new ConversationResource($talked, searched: $searched))->jsonSerialize();
        self::assertSame('Le devis des Dupont est à 1 200 euros', $shown('des dupont')['excerpt']);
        self::assertSame('…devis des Dupont est à 1 200 euros', $shown('euros')['excerpt']);
        self::assertNull($shown('Hello')['excerpt']);
        self::assertArrayNotHasKey('excerpt', $shown(''));
    }

    private function database(): EntityManager
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        // The entities alone: read from the whole of src/, it loads thousands of files.
        $entities = glob(dirname(__DIR__, 3) . '/src/*/Domain/Entities', GLOB_ONLYDIR);
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: $entities, isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return $em;
    }
}
