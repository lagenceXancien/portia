<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\StoredMessageParts;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Application;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * A parked turn reads its message again before and after starting the computer's work. On a real database, with
 * the parts it just wrote and a dismiss stored meanwhile (live 15/12: the work never went out).
 */
final class StoredMessagePartsTest extends TestCase
{
    private EntityManagerInterface $em;

    /** @var array<string,?string> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['DB_DRIVER', 'SQLITE_PATH'] as $key) {
            $this->previousEnvironment[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();
        $this->em = $container->get(EntityManagerInterface::class);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        $this->em->close();
        foreach ($this->previousEnvironment as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function testAParkedMessageReadsTheDismissStoredMeanwhile(): void
    {
        $parked = $this->parkedMessage();
        $this->storeDismiss($parked);

        (new StoredMessageParts($this->em))->reload($parked);

        $part = $parked->getParts()->all()[0];
        $this->assertInstanceOf(ToolPart::class, $part);
        $this->assertSame(['result', '{"declined":true}'], [$part->state, $part->result]);
    }

    public function testAParkedMessageReadsItsOwnStoredPartsUnchanged(): void
    {
        $parked = $this->parkedMessage();

        (new StoredMessageParts($this->em))->reload($parked);

        $part = $parked->getParts()->all()[0];
        $this->assertInstanceOf(ToolPart::class, $part);
        $this->assertSame(['call', null], [$part->state, $part->result]);
    }

    public function testWritingWhatWasReadKeepsTheStoredParts(): void
    {
        $parked = $this->parkedMessage();
        $this->storeDismiss($parked);

        (new StoredMessageParts($this->em))->reload($parked);
        $this->em->flush();

        $this->assertStringContainsString('{\"declined\":true}', (string) $this->storedJson($parked));
    }

    /**
     * MySQL hands the parts back with their keys in its own order. The part collection puts them back in its own: the
     * message does not change, so the flush at the end of the request writes nothing over a dismiss stored after the
     * read (review of 15/12).
     */
    public function testTheSamePartsInMysqlsKeyOrderAreNotWrittenBackOverALaterDismiss(): void
    {
        $parked = $this->parkedMessage();
        $reordered = array_map(
            static fn (array $part): array => array_reverse($part, true),
            json_decode((string) $this->storedJson($parked), true)
        );
        $this->em->getConnection()->executeStatement(
            'UPDATE message SET parts = ? WHERE id = ?',
            [json_encode($reordered), $parked->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY]
        );

        (new StoredMessageParts($this->em))->reload($parked);
        $this->storeDismiss($parked);
        $this->em->flush();

        $this->assertStringContainsString('{\"declined\":true}', (string) $this->storedJson($parked));
    }

    public function testDoctrineCannotRefreshItInstead(): void
    {
        $parked = $this->parkedMessage();
        $this->storeDismiss($parked);

        $this->expectExceptionMessage('readonly property');
        $this->em->refresh($parked);
    }

    /** An answer parked on a computer call, written by this entity manager as the turn writes it. */
    private function parkedMessage(): MessageEntity
    {
        $user = new UserEntity(new Email('parked@example.test'), new FirstName('Sana'), new LastName('Test'));
        $conversation = new ConversationEntity($user->getCurrentWorkspace(), $user);
        $model = new Model('test-chat-model');
        $question = MessageEntity::userMessage($conversation, new Content('Écris fin.txt'), $user, $model, new CreditCount(0));
        $parked = MessageEntity::assistantMessage($conversation, new Content(''), $question, new CreditCount(0), $model);
        $this->em->persist($user);
        $this->em->persist($conversation);
        $this->em->flush();

        $parked->setParts(new PartCollection([new ToolPart('call-1', 'on_my_computer_change', ['action' => 'write_file'], 'call')]));
        $this->em->flush();

        return $parked;
    }

    /** What « Arrêter d'attendre » stores from another request: the call answered. */
    private function storeDismiss(MessageEntity $parked): void
    {
        $parts = $parked->getParts()->replaceToolById(
            'call-1',
            new ToolPart('call-1', 'on_my_computer_change', ['action' => 'write_file'], 'result', '{"declined":true}')
        );
        $this->em->getConnection()->executeStatement(
            'UPDATE message SET parts = ? WHERE id = ?',
            [json_encode($parts->toArray()), $parked->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY]
        );
    }

    private function storedJson(MessageEntity $message): string|false
    {
        return $this->em->getConnection()->fetchOne(
            'SELECT parts FROM message WHERE id = ?',
            [$message->getId()->getValue()->getBytes()],
            [ParameterType::BINARY]
        );
    }
}
