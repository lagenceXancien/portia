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
use Ai\Domain\ValueObjects\Parts\PartCollection;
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
use Doctrine\DBAL\Connection;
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

    /** @var list<string> the calls release() was asked for */
    public array $released = [];

    /** What the fake tool's release() returns. */
    public array $releaseOutcome = ['status' => 'released'];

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
        $this->assertSame([], $this->released, 'still waited for: nothing is released');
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

    public function testADismissStoredBeforeTheStartStartsNothing(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $this->turn($conversation, $workspace, $user, $this->parkingStream(), null, null, self::dismissed(...));

        $this->assertSame([], $this->started, 'the call was answered meanwhile: nothing goes out');
        $this->assertSame([], $this->released);
    }

    public function testADismissStoredDuringTheStartReleasesTheWorkAtOnce(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $reads = 0;

        $this->turn($conversation, $workspace, $user, $this->parkingStream(), null, null, function (MessageEntity $message) use (&$reads): void {
            if (++$reads === 2) {
                self::dismissed($message);
            }
        });

        $this->assertCount(1, $this->started);
        $this->assertSame(['call-1'], $this->released, 'what went out for a call answered meanwhile is stopped');
    }

    /** @return array{0: string, 1: int} the parked call's stored result, and the flushes after the start */
    private function dismissedDuringTheStart(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $reads = 0;

        $stream = $this->turn($conversation, $workspace, $user, $this->parkingStream(), null, null, function (MessageEntity $message) use (&$reads): void {
            if (++$reads === 2) {
                self::dismissed($message);
            }
        });
        $messages = array_values(array_filter(iterator_to_array($stream, false), static fn ($item) => $item instanceof MessageEntity));
        $part = $messages[array_key_last($messages)]->getParts()->all()[0];

        return [$part->result, $this->flushes - $this->started[0]['flushes']];
    }

    public function testADismissDuringTheStartGivesWayToAReleaseThatSaysTheWorkMayHaveRun(): void
    {
        $this->releaseOutcome = ['status' => 'stopped', 'declined' => true, 'result' => 'taken', 'may_have_run' => true];

        [$result, $flushes] = $this->dismissedDuringTheStart();

        $this->assertSame($this->releaseOutcome, json_decode($result, true), 'the computer had it: « not done » would be wrong');
        $this->assertGreaterThan(0, $flushes, 'and it is saved');
    }

    public function testADismissDuringTheStartKeepsItsWordWhenNothingRan(): void
    {
        $this->releaseOutcome = ['status' => 'stopped', 'declined' => true, 'result' => 'dropped'];

        [$result] = $this->dismissedDuringTheStart();

        $this->assertSame('{"declined":true}', $result);
    }

    public function testANewTurnUnderAParkedAnswerReleasesItsWork(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parked = $this->parkedAnswer($conversation, $user);

        $this->turn($conversation, $workspace, $user, $this->plainStream(), null, function (GenerateMessageCommand $cmd) use ($parked): void {
            $cmd->setPrompt('Laisse tomber, autre chose');
            $cmd->setParent((string) $parked->getId());
        });

        $this->assertSame(['call-1'], $this->released);
        $this->assertSame(['result', '{"status":"released"}'], [$parked->getParts()->all()[0]->state, $parked->getParts()->all()[0]->result]);
    }

    public function testGeneratingAParkedAnswerAgainReleasesItsWork(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parked = $this->parkedAnswer($conversation, $user);

        $this->turn($conversation, $workspace, $user, $this->plainStream(), null, function (GenerateMessageCommand $cmd) use ($parked): void {
            $cmd->setParent((string) $parked->getId());
        });

        $this->assertSame(['call-1'], $this->released);
    }

    public function testAnsweringTheQuestionAgainReleasesItsParkedAnswer(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $parked = $this->parkedAnswer($conversation, $user);

        // Generated again from the question itself, not from the parked answer.
        $this->turn($conversation, $workspace, $user, $this->plainStream(), null, function (GenerateMessageCommand $cmd) use ($parked): void {
            $cmd->setParent((string) $parked->getParent()->getId());
        });

        $this->assertSame(['call-1'], $this->released);
        $this->assertSame('result', $parked->getParts()->all()[0]->state);
    }

    public function testAnsweringAgainLooksAtTheNewestAnswersOnly(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $question = Fixtures::userMessage($conversation, $user, 'Écris le devis');
        $answers = [];
        for ($i = 0; $i <= QuestionAnswerResolver::MAX_SIBLINGS; $i++) {
            $answers[] = $answer = Fixtures::assistantMessage($conversation, $question);
            $answer->setParts(new PartCollection([new ToolPart('call-' . $i, 'park_me', [], 'call')]));
        }
        $elsewhere = Fixtures::assistantMessage($conversation, Fixtures::userMessage($conversation, $user, 'Autre chose'));
        $elsewhere->setParts(new PartCollection([new ToolPart('call-x', 'park_me', [], 'call')]));
        $tool = $this->tool($conversation, null);
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('findForMessage')->willReturn($tool);

        $released = (new QuestionAnswerResolver($tools))->releaseDeferredAnswersTo($question);

        $this->assertSame(QuestionAnswerResolver::MAX_SIBLINGS, $released);
        $this->assertSame('call', $answers[0]->getParts()->all()[0]->state, 'the oldest is left to the cron');
        $this->assertSame('result', $answers[QuestionAnswerResolver::MAX_SIBLINGS]->getParts()->all()[0]->state);
        $this->assertSame('call', $elsewhere->getParts()->all()[0]->state, 'an answer to another question is left alone');
    }

    private function parkedAnswer(ConversationEntity $conversation, UserEntity $user): MessageEntity
    {
        $question = Fixtures::userMessage($conversation, $user, 'Écris le devis sur mon ordinateur');
        $parked = Fixtures::assistantMessage($conversation, $question);
        $parked->setParts(new PartCollection([new ToolPart('call-1', 'park_me', ['action' => 'write_file'], 'call')]));

        return $parked;
    }

    /** The parked call as a dismiss stores it. */
    private static function dismissed(MessageEntity $message): void
    {
        $parts = $message->getParts();
        foreach ($parts->all() as $part) {
            if ($part instanceof ToolPart && $part->state === 'call') {
                $message->setParts($parts->replaceToolById($part->id, new ToolPart($part->id, $part->name, $part->params, 'result', '{"declined":true}')));
            }
        }
    }

    private function plainStream(): \Generator
    {
        return (function (): \Generator {
            yield new Chunk(new Token('Bien sûr.'));

            return new CreditCount(0);
        })();
    }

    private function parkingStream(): \Generator
    {
        return (function (): \Generator {
            yield new ToolCallPart('call-1', 'park_me', ['action' => 'write_file']);

            return new CreditCount(0);
        })();
    }

    /**
     * @param null|callable(GenerateMessageCommand): void $configure the request, a new message by default
     * @param null|callable(MessageEntity): void $refresh what reading a message again from storage finds
     * @return \ArrayIterator the handler's stream, already consumed
     */
    private function turn(ConversationEntity $conversation, WorkspaceEntity $workspace, UserEntity $user, \Generator $stream, ?array $result, ?callable $configure = null, ?callable $refresh = null): \ArrayIterator
    {
        $tool = $this->tool($conversation, $result);
        $tools = $this->createMock(ToolCollection::class);
        $tools->method('find')->willReturnCallback(fn (string $key) => $key === 'park_me' ? $tool : null);
        $tools->method('getToolsForMessage')->willReturnCallback(static function (): \Generator {
            yield from [];
        });
        $tools->method('findForMessage')->willReturnCallback(fn (MessageEntity $message, string $key) => $key === 'park_me' ? $tool : null);

        $service = $this->createMock(MessageServiceInterface::class);
        $service->method('generateMessage')->willReturn($stream);
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush')->willReturnCallback(function (): void {
            $this->flushes++;
        });
        // Doctrine cannot refresh a message whose parts changed since it loaded them (live 15/12): the turn reads
        // the stored parts itself.
        $em->method('refresh')->willThrowException(new \LogicException('Attempting to change readonly property Ai\Domain\ValueObjects\Parts::$data.'));
        $stored = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(function (string $sql, array $params) use ($conversation, $refresh, &$stored): string|false {
            foreach ($conversation->getMessages() as $message) {
                $id = $message->getId()->getValue()->getBytes();
                if ($id === $params[0]) {
                    $stored[$id] ??= clone $message;
                    if ($refresh !== null) {
                        $refresh($stored[$id]);
                    }

                    return json_encode($stored[$id]->getParts()->toArray());
                }
            }

            return false;
        });
        $em->method('getConnection')->willReturn($connection);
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
        if ($configure !== null) {
            $configure($cmd);
        } else {
            $cmd->setPrompt('Écris le devis sur mon ordinateur');
        }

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

            public function answer(MessageEntity $parked, ToolPart $call, array $answers): array
            {
                return [];
            }

            public function release(MessageEntity $parked, ToolPart $call): array
            {
                $this->test->released[] = $call->id;

                return $this->test->releaseOutcome;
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
