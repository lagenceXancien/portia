<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\QuestionAnswerResolver;
use Ai\Application\Services\Titler;
use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Token;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Ai\Infrastructure\Services\Tools\AbstractTool;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\DeferredToolInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * A turn parked on work done elsewhere (DeferredToolInterface, the person's computer) starts that work only once the
 * parked message and AWAITING_INPUT are stored, and ends on the result when the work cannot go out (PR 8 lot 5b).
 */
final class DeferredToolTurnTest extends TestCase
{
    private int $flushes = 0;

    /** @var list<array{flushes:int,state:State,parts:array}> what start() saw, each time */
    private array $started = [];

    public function testTheWorkStartsOnlyOnceTheParkedTurnIsStored(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $this->turn($conversation, $workspace, $user, $this->parkingStream(), null);

        $this->assertCount(1, $this->started, 'started once');
        $this->assertSame(State::AWAITING_INPUT, $this->started[0]['state']);
        $this->assertSame($this->flushes, $this->started[0]['flushes'], 'everything was flushed before, nothing after');
        $this->assertSame(['call'], array_column($this->started[0]['parts'], 'state'), 'the call it starts is the one parked');
        $this->assertSame(State::AWAITING_INPUT, $conversation->getState());
    }

    public function testATurnThatDidNotParkStartsNothing(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $this->turn($conversation, $workspace, $user, (function (): \Generator {
            yield new Chunk(new Token('Voilà.'));

            return new CreditCount(0);
        })(), null);

        $this->assertSame([], $this->started);
        $this->assertNotSame(State::AWAITING_INPUT, $conversation->getState());
    }

    public function testWorkThatCannotGoOutEndsTheTurnOnItsResult(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $chunks = iterator_to_array($this->turn($conversation, $workspace, $user, $this->parkingStream(), ['status' => 'offline']), false);

        $assistant = $conversation->getLastMessage();
        $part = $assistant->getParts()->all()[0];
        $this->assertInstanceOf(ToolPart::class, $part);
        $this->assertSame(['result', '{"status":"offline"}'], [$part->state, $part->result]);
        $this->assertNotSame(State::AWAITING_INPUT, $conversation->getState(), 'the turn is over, it does not hang');
        $this->assertGreaterThan($this->started[0]['flushes'], $this->flushes, 'and that is stored');
        $messages = array_values(array_filter($chunks, fn ($chunk): bool => $chunk instanceof MessageEntity));
        $this->assertSame($assistant, $messages[array_key_last($messages)], 'the page receives the resolved message last');
    }

    private function parkingStream(): \Generator
    {
        return (function (): \Generator {
            yield new ToolCallPart('call-1', 'park_me', ['action' => 'write_file']);

            return new CreditCount(0);
        })();
    }

    /** @return \Generator the handler's stream, already consumed */
    private function turn(ConversationEntity $conversation, WorkspaceEntity $workspace, UserEntity $user, \Generator $stream, ?array $result): \ArrayIterator
    {
        $tool = $this->tool($conversation, $result);
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('find')->willReturnCallback(fn (string $key) => $key === 'park_me' ? $tool : null);
        $tools->method('getToolsForMessage')->willReturnCallback(static function (): \Generator {
            yield from [];
        });

        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturn($stream);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush')->willReturnCallback(function (): void {
            $this->flushes++;
        });
        $access = $this->createMock(WorkspaceModelAccessService::class);
        $access->method('isAccessible')->willReturn(true);

        $handler = new GenerateMessageCommandHandler(
            new Titler($factory, 'gpt-4.1-mini'),
            $em,
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(AssistantRepositoryInterface::class),
            $this->createMock(WorkFolderRepositoryInterface::class),
            $factory,
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(CdnInterface::class),
            $this->createMock(DocumentReader::class),
            $this->createMock(VectorStoreInterface::class),
            $access,
            resolver: new QuestionAnswerResolver($tools),
            tools: $tools,
        );

        $cmd = new GenerateMessageCommand($workspace, $user, $conversation, 'test-chat-model');
        $cmd->setPrompt('Écris le devis sur mon ordinateur');

        return new \ArrayIterator(iterator_to_array($handler->handle($cmd), false));
    }

    private function tool(ConversationEntity $conversation, ?array $result): DeferredToolInterface
    {
        $test = $this;

        return new class ($test, $conversation, $result) extends AbstractTool implements DeferredToolInterface {
            public function __construct(private DeferredToolTurnTest $test, private ConversationEntity $conversation, private ?array $result)
            {
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getDefinitions(): array
            {
                return [];
            }

            public function call(ConversationEntity $conversation, WorkspaceEntity $workspace, UserEntity $user, ?VectorSearchContextInterface $assistant = null, ?array $params = null): CallResponse
            {
                throw new \LogicException('never called by the loop');
            }

            public function normalizeAnswer(ConversationEntity $conversation, ToolPart $call, array $answers): array
            {
                return [];
            }

            public function start(MessageEntity $parked, ToolPart $call, WorkspaceEntity $workspace, UserEntity $user): ?array
            {
                $this->test->saw(array_map(fn ($p) => $p->toArray(), $parked->getParts()->all()), $this->conversation->getState());

                return $this->result;
            }
        };
    }

    /** @internal what the deferred tool saw when started */
    public function saw(array $parts, State $state): void
    {
        $this->started[] = ['flushes' => $this->flushes, 'state' => $state, 'parts' => $parts];
    }
}
