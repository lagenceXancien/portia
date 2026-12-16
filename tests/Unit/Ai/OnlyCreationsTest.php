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

    private function database(): EntityManager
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
}
