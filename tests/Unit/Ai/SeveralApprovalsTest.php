<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\QuestionAnswerResolver;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\ApprovalToolInterface;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ParkedCalls;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\ValueObjects\CreditCount;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Fixtures;

/** Several actions of one answer wait for their yes or no together, and none is ever made twice. */
final class SeveralApprovalsTest extends TestCase
{
    private MessageEntity $message;
    private ToolCollection $tools;
    private QuestionAnswerResolver $resolver;

    /** @var list<string> */
    private array $made = [];
    private ?string $breaksOn = null;

    protected function setUp(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $asked = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Écris à Awa et à Modou');
        $this->message = MessageEntity::assistantMessage($asked->getConversation(), new PartCollection([
            new ToolPart('c1', 'mail', ['to' => 'awa'], 'call'),
            new ToolPart('c2', 'mail', ['to' => 'modou'], 'call'),
        ]), $asked, new CreditCount(0), $asked->getModel());

        $mail = $this->createMock(ApprovalToolInterface::class);
        $mail->method('normalizeAnswer')->willReturnCallback(function ($conversation, ToolPart $call, array $answer) {
            if (($answer['decision'] ?? '') !== 'allow_once') {
                return ['approved' => false, 'message' => ParkedCalls::declined($answer)];
            }
            $this->made[] = $call->params['to'];
            if ($this->breaksOn === $call->id) {
                throw new RuntimeException('the server stops here');
            }

            return ['approved' => true, 'result' => 'sent'];
        });
        $question = $this->createMock(InteractiveToolInterface::class);
        $this->tools = $this->createMock(ToolCollection::class);
        $this->tools->method('getToolsForMessage')->willReturn(new \ArrayIterator([]));
        $this->tools->method('find')->willReturnCallback(fn (string $name) => $name === 'mail' ? $mail : $question);
        $this->resolver = new QuestionAnswerResolver($this->tools);
    }

    public function testEachActionGetsItsOwnAnswerAndTheReasonOfANoIsRead(): void
    {
        $this->answer(['calls' => ['c1' => ['decision' => 'allow_once'],
            'c2' => ['decision' => 'deny', 'reason' => 'Écris plutôt à Fatou']]]);

        self::assertSame(['awa'], $this->made);
        self::assertStringContainsString('sent', $this->result('c1'));
        self::assertStringContainsString('Fatou', $this->result('c2'));
        self::assertNull($this->message->getMeta('answer_under_way'));
    }

    public function testNothingIsMadeWhileOneAnswerIsMissingAndClosingTheCardRefusesAll(): void
    {
        try {
            $this->answer(['calls' => ['c1' => ['decision' => 'allow_once']]]);
            self::fail('One answer is missing.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->made);
        }

        $this->answer(['answers' => [], 'declined' => true]);
        self::assertSame([], $this->made);
        self::assertStringContainsString('declined', $this->result('c1') . $this->result('c2'));
    }

    public function testAnActionCutByAStopOfTheServerIsNeverMadeAgain(): void
    {
        $yes = ['decision' => 'allow_once'];
        $this->breaksOn = 'c1';
        try {
            $this->answer(['calls' => ['c1' => $yes, 'c2' => $yes]]);
            self::fail('The server stopped.');
        } catch (RuntimeException) {
            self::assertSame(['awa'], $this->made);
        }

        $this->answer(['calls' => ['c1' => $yes, 'c2' => $yes]]);
        self::assertSame(['awa', 'modou'], $this->made);
        self::assertStringContainsString('Check before doing it again', $this->result('c1'));
    }

    public function testActionsAreAskedTogetherAndAQuestionAlone(): void
    {
        $call = static fn (string $id, string $name): array => ['id' => $id, 'name' => $name, 'params' => []];
        $ids = fn (array ...$calls): array => array_column(ParkedCalls::of($calls, $this->tools), 'id');

        self::assertSame(['1', '3'], $ids($call('1', 'mail'), $call('2', 'ask'), $call('3', 'mail')));
        self::assertSame(['1'], $ids($call('1', 'ask'), $call('2', 'mail')));
    }

    private function answer(array $answers): void
    {
        $this->resolver->resolve($this->message->getConversation(), $this->message, $answers);
    }

    private function result(string $id): string
    {
        foreach ($this->message->getParts()->all() as $part) {
            if ($part instanceof ToolPart && $part->id === $id) {
                return (string) json_encode(json_decode((string) $part->result, true), JSON_UNESCAPED_UNICODE);
            }
        }

        return '';
    }
}
