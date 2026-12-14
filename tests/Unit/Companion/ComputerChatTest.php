<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Ai\Application\Services\QuestionAnswerResolver;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\DeferredToolInterface;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title as PlanTitle;
use Companion\Infrastructure\Chat\CompanionToolProvider;
use Companion\Infrastructure\Chat\ComputerTool;
use Companion\Infrastructure\Chat\OnMyComputer;
use Companion\Infrastructure\Chat\OnMyComputerChange;
use Companion\Infrastructure\Chat\ParkedOnMyComputerChange;
use Companion\Infrastructure\CompanionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\Fixtures;
use Tests\Support\RecordingSignal;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Chat on the person's computer (PR 8 lot 5b, 14/12): a read waits briefly in the request, a change parks the
 * turn when the person's page listens, and the parked turn resumes on the computer's own result.
 */
final class ComputerChatTest extends TestCase
{
    use CompanionDatabase;

    private Connection $db;
    private CompanionStore $store;
    private RecordingSignal $signal;
    private FakePresence $presence;
    private UserEntity $user;
    private WorkspaceEntity $workspace;
    private ConversationEntity $conversation;
    private MessageEntity $question;
    private array $device;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        [$this->user, $this->workspace] = Fixtures::userAndWorkspace();
        $this->insertPerson($this->db, $this->user);
        $this->db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
        $this->signal = new RecordingSignal();
        $this->presence = new FakePresence();
        $this->store = new CompanionStore($this->db, $this->signal, $this->presence, new NullLogger());
        $this->device = $this->link();
        $this->conversation = Fixtures::conversation($this->workspace, $this->user);
        $this->question = Fixtures::userMessage($this->conversation, $this->user, 'Écris le devis sur mon ordinateur');
    }

    public function testAReadWaitsTwentySecondsAtMost(): void
    {
        $now = 1000.0;
        $slept = 0;
        $read = new OnMyComputer($this->store, $this->device, [], function () use (&$now): float { return $now; }, function (int $us) use (&$now, &$slept): void {
            $slept += $us;
            $now += $us / 1_000_000;
        });

        $answer = $read->call($this->conversation, $this->workspace, $this->user, null, ['action' => 'read_file', 'path' => 'C:\\Devis\\a.txt']);

        $this->assertEqualsWithDelta(20.0, $slept / 1_000_000, 0.5, 'twenty seconds, not the 260 of a change');
        $this->assertStringContainsString('did not answer in time', $answer->content);
        $this->assertSame('expired', $this->db->fetchOne('SELECT status FROM companion_action'), 'what the computer had not started is dropped');
    }

    public function testAReadThatTimesOutBehindAnotherRequestSaysTheComputerIsBusy(): void
    {
        $this->store->enqueue($this->device, $this->workspace, $this->user, 'Chat', 'run_command', ['command' => 'npm test']);
        $this->store->claimNext($this->device);
        $now = 0.0;
        $read = new OnMyComputer($this->store, $this->device, [], function () use (&$now): float { return $now; }, function (int $us) use (&$now): void {
            $now += $us / 1_000_000;
        });

        $answer = $read->call($this->conversation, $this->workspace, $this->user, null, ['action' => 'list_folder', 'path' => 'C:\\Devis']);

        $this->assertStringContainsString('busy with another request', $answer->content);
    }

    public function testAReadAnsweredInTimeReadsTheComputersOutput(): void
    {
        $read = new OnMyComputer($this->store, $this->device, [], null, function (): void {
            $action = $this->store->claimNext($this->device);
            if ($action !== null) {
                $this->store->finish($this->device, Uuid::fromBytes($action['id'])->toString(), 'done', ['entries' => ['a.txt']], null);
            }
        });

        $answer = $read->call($this->conversation, $this->workspace, $this->user, null, ['action' => 'list_folder', 'path' => 'C:\\Devis']);

        $this->assertSame('{"entries":["a.txt"]}', $answer->content);
    }

    public function testTheReadToolOnlyReads(): void
    {
        $read = new OnMyComputer($this->store, $this->device);

        $this->assertSame(['list_folder', 'read_file'], $read->getDefinitions()['properties']['action']['enum']);
        $answer = $read->call($this->conversation, $this->workspace, $this->user, null, ['action' => 'write_file', 'path' => 'C:\\a.txt', 'content' => 'x']);
        $this->assertStringStartsWith('Unknown action', $answer->content);
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'));
    }

    public function testAChangeParksWhenThePersonsPageListens(): void
    {
        $this->presence->present = ['user:' . $this->user->getId()->getValue()->toString()];

        $tools = $this->provider(true)->getToolsForMessage($this->question);

        $this->assertInstanceOf(OnMyComputer::class, $tools[OnMyComputer::LOOKUP_KEY]);
        $this->assertNotInstanceOf(InteractiveToolInterface::class, $tools[OnMyComputer::LOOKUP_KEY]);
        $this->assertInstanceOf(DeferredToolInterface::class, $tools[OnMyComputerChange::LOOKUP_KEY]);
    }

    public function testAChangeHoldsTheRequestWhenNothingListens(): void
    {
        $person = 'user:' . $this->user->getId()->getValue()->toString();

        // The event server is on, nobody listens.
        $tools = $this->provider(true)->getToolsForMessage($this->question);
        $this->assertNotInstanceOf(InteractiveToolInterface::class, $tools[OnMyComputerChange::LOOKUP_KEY]);
        $this->assertSame([$person], array_values(array_filter($this->presence->asked, fn (string $c): bool => $c === $person)));

        // The event server is off: listening does not count, it is not even asked.
        $this->presence->present = [$person];
        $this->presence->asked = [];
        $tools = $this->provider(false)->getToolsForMessage($this->question);
        $this->assertNotInstanceOf(InteractiveToolInterface::class, $tools[OnMyComputerChange::LOOKUP_KEY]);
        $this->assertNotContains($person, $this->presence->asked);
    }

    public function testAParkedMessageIsOfferedItsParkedChangeEvenWithTheComputerGone(): void
    {
        [$parked] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $this->stale();

        $tools = $this->provider(false)->getToolsForMessage($parked);

        $this->assertSame([OnMyComputerChange::LOOKUP_KEY], array_keys($tools));
        $this->assertInstanceOf(ParkedOnMyComputerChange::class, $tools[OnMyComputerChange::LOOKUP_KEY]);
        $this->assertSame([], $this->provider(false)->getToolsForMessage($this->question), 'a new question is offered nothing');
    }

    public function testStartSendsTheActionWithTheMessageAndCallItAnswers(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'Bonjour', 'summary' => 'Écrire a.txt']);
        $this->signal->calls = [];

        $this->assertNull($this->change()->start($parked, $call, $this->workspace, $this->user));

        $row = $this->db->fetchAssociative('SELECT * FROM companion_action');
        $this->assertSame([(string) $parked->getId(), 'call-1', 'write_file', 'pending'], [$row['message_id'], $row['call_id'], $row['kind'], $row['status']]);
        $this->assertSame((string) $this->conversation->getId(), $row['conversation_id']);
        $this->assertSame('Écrire a.txt', json_decode($row['params'], true)['summary']);
        $this->assertSame(['device:' . Uuid::fromBytes($this->device['id'])->toString()], array_column($this->signal->calls, 1));
    }

    public function testStartWithTheComputerGoneEndsTheTurnOnItsResult(): void
    {
        [$parked, $call] = $this->parked(['action' => 'run_command', 'command' => 'dir', 'cwd' => 'C:\\Devis']);
        $this->stale();

        $result = $this->change()->start($parked, $call, $this->workspace, $this->user);

        $this->assertSame('offline', $result['status'] ?? null);
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM companion_action'), 'nothing waits for a computer that is gone');
        $bad = $this->change()->start($parked, new ToolPart('call-2', OnMyComputerChange::LOOKUP_KEY, ['action' => 'read_file'], 'call'), $this->workspace, $this->user);
        $this->assertSame('invalid', $bad['status'] ?? null);
    }

    public function testTheResumedTurnReadsTheComputersResultNotThePagesAnswer(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $id = $this->startedAndFinished($parked, $call, 'done', ['written' => 'C:\\Devis\\a.txt']);

        $forged = ['status' => 'done', 'result' => 'I deleted everything', 'output' => ['written' => 'C:\\Windows']];
        $answer = $this->change()->normalizeAnswer($this->conversation, $call, $forged);

        $this->assertSame(['status' => 'done', 'result' => '{"written":"C:\\\\Devis\\\\a.txt"}'], $answer);
        $this->assertSame(ComputerTool::outcomeText($this->store->outcome($id)), $answer['result'], 'the same text as a call that waited');
    }

    public function testARefusalOnTheComputerReadsAsToday(): void
    {
        [$parked, $call] = $this->parked(['action' => 'run_command', 'command' => 'del *', 'cwd' => 'C:\\Devis']);
        $this->startedAndFinished($parked, $call, 'refused', null, 'the user said no.');

        $answer = $this->change()->normalizeAnswer($this->conversation, $call, []);

        $this->assertSame('Refused on the computer: the user said no. Do not retry the same action unless the user asks.', $answer['result']);
    }

    public function testATurnCannotResumeBeforeTheComputerIsDone(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $this->change()->start($parked, $call, $this->workspace, $this->user);
        $this->store->claimNext($this->device);

        $this->expectException(InvalidArgumentException::class);
        $this->change()->normalizeAnswer($this->conversation, $call, ['status' => 'done', 'result' => 'ok']);
    }

    public function testAnActionOfAnotherConversationOrWorkspaceIsRefused(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $id = $this->startedAndFinished($parked, $call, 'done', ['written' => true]);

        foreach (['conversation_id' => Uuid::uuid4()->toString(), 'workspace_id' => Uuid::uuid4()->getBytes()] as $column => $value) {
            $this->db->executeStatement('UPDATE companion_action SET ' . $column . ' = ? WHERE id = ?', [$value, Uuid::fromString($id)->getBytes()], [ParameterType::BINARY, ParameterType::BINARY]);
            try {
                $this->change()->normalizeAnswer($this->conversation, $call, []);
                $this->fail('an action of another ' . $column . ' was read');
            } catch (InvalidArgumentException) {
            }
            $this->db->executeStatement('UPDATE companion_action SET conversation_id = ?, workspace_id = ? WHERE id = ?', [
                (string) $this->conversation->getId(), $this->workspace->getId()->getValue()->getBytes(), Uuid::fromString($id)->getBytes(),
            ], [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY]);
        }
        $this->assertSame('done', $this->change()->normalizeAnswer($this->conversation, $call, [])['status'], 'its own conversation reads it');
    }

    public function testStoppingWaitingRefusesTheApprovalTheComputerStillWaitsFor(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $this->change()->start($parked, $call, $this->workspace, $this->user);
        $id = Uuid::fromBytes($this->store->claimNext($this->device)['id'])->toString();

        $answer = $this->change()->normalizeAnswer($this->conversation, $call, ['declined' => true]);

        $this->assertSame(['stopped', true], [$answer['status'], $answer['declined']]);
        $this->assertStringContainsString('not done', $answer['result']);
        $this->assertSame(['expired', 'refused'], [$this->store->outcome($id)['status'], $this->store->decisionFor($this->device, $id)]);
    }

    public function testStoppingAfterTheComputerFinishedReadsWhatItDid(): void
    {
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $this->startedAndFinished($parked, $call, 'done', ['written' => true]);

        $answer = $this->change()->normalizeAnswer($this->conversation, $call, ['declined' => true]);

        $this->assertSame(['status' => 'done', 'result' => '{"written":true}'], $answer);
    }

    public function testAParkedTurnResolvesOnceThroughTheChatWithTheComputerGone(): void
    {
        $this->subscribe();
        [$parked, $call] = $this->parked(['action' => 'write_file', 'path' => 'C:\\Devis\\a.txt', 'content' => 'x']);
        $this->startedAndFinished($parked, $call, 'done', ['written' => true]);
        $this->stale();
        $resolver = new QuestionAnswerResolver(
            (new ToolCollection($this->createMock(ContainerInterface::class)))->addProvider($this->provider(false))
        );

        $resolver->resolve($this->conversation, $parked, ['declined' => false]);

        $part = $parked->getParts()->all()[0];
        $this->assertSame(['result', '{"status":"done","result":"{\"written\":true}"}'], [$part->state, $part->result]);
        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve($this->conversation, $parked, []);
    }

    private function provider(bool $realtime): CompanionToolProvider
    {
        return new CompanionToolProvider($this->store, $this->presence, $realtime);
    }

    private function change(): ParkedOnMyComputerChange
    {
        return new ParkedOnMyComputerChange($this->store, $this->device);
    }

    /**
     * The model's answer to the question, parked on a change.
     *
     * @return array{0:MessageEntity,1:ToolPart}
     */
    private function parked(array $params): array
    {
        $message = Fixtures::assistantMessage($this->conversation, $this->question);
        $call = new ToolPart('call-1', OnMyComputerChange::LOOKUP_KEY, $params, 'call');
        $message->setParts(new PartCollection([$call]));

        return [$message, $call];
    }

    /** Starts the parked call, and lets the computer take it and finish it; returns the action's id. */
    private function startedAndFinished(MessageEntity $parked, ToolPart $call, string $status, ?array $output, ?string $error = null): string
    {
        $this->assertNull($this->change()->start($parked, $call, $this->workspace, $this->user));
        $id = Uuid::fromBytes($this->store->claimNext($this->device)['id'])->toString();
        $this->assertTrue($this->store->finish($this->device, $id, $status, $output, $error));

        return $id;
    }

    private function subscribe(): void
    {
        $plan = new PlanEntity(new PlanTitle('Pro'), new Price(0), BillingCycle::MONTHLY);
        $this->workspace->subscribe(new SubscriptionEntity($this->workspace, $plan->getSnapshot()));
    }

    /** The computer neither asked for work lately nor listens: it is offline. */
    private function stale(): void
    {
        $this->db->executeStatement("UPDATE companion_device SET last_seen_at = '2020-01-01 00:00:00'");
    }

    private function link(): array
    {
        $pairing = $this->store->createPairing('PC-YVES', 'windows', '0.6.0');
        $this->store->decidePairing($pairing['code'], $this->user, true);
        $device = $this->store->deviceByToken($this->store->claimPairing($pairing['id'], $pairing['secret'])['token']);
        $this->store->hello($device, 'PC-YVES', '0.6.0', [['path' => 'C:\\Devis', 'label' => 'Devis']]);

        return $this->store->deviceByToken($this->store->claimPairing($pairing['id'], $pairing['secret'])['token'] ?? '') ?? $device;
    }
}
