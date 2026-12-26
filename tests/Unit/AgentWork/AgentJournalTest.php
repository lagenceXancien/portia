<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentJournal, MissionTools};
use AgentWork\Domain\{AuthorizationMode, MissionException};
use Laminas\Diactoros\Response\JsonResponse;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\ServerRequestHandler;
use Presentation\Services\PortiaApi;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Tests\Support\AgentBench;

/** What a person's Agents did, read back action by action, and taken back when it can be. */
final class AgentJournalTest extends TestCase
{
    use AgentBench;

    private const FOLDER = '/api/work-folders/01a1dab4-9467-71ed-b04c-38060c0eeda8';

    /** @var array<string,array<string,mixed>> what Portia holds, by address */
    private array $held = [];
    private MissionTools $tools;
    private AgentJournal $journal;
    private ?string $secret;

    protected function setUp(): void
    {
        $this->openBench();
        $this->secret = $_ENV['JWT_TOKEN'] ?? null;
        $_ENV['JWT_TOKEN'] = str_repeat('t', 64);
        $portia = $this->createMock(ServerRequestHandler::class);
        $portia->method('handle')->willReturnCallback($this->answer(...));
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
            CanonicalPublicUrl::class => new CanonicalPublicUrl('example.test'),
            ServerRequestHandler::class => $portia,
        });
        $this->tools = $this->realTools();
        foreach (['portia' => new PortiaApi($container), 'libraryItems' => null] as $part => $given) {
            (new \ReflectionProperty(MissionTools::class, $part))->setValue($this->tools, $given);
        }
        $this->journal = new AgentJournal($this->store, $this->tools);
    }

    protected function tearDown(): void
    {
        $_ENV['JWT_TOKEN'] = $this->secret;
    }

    public function testWhatAnAgentCreatedAndChangedIsReadBackAndTakenBack(): void
    {
        $task = ['title' => 'Local', 'due_at' => 1767225600];
        $made = $this->acts('POST', self::FOLDER . '/tasks', ['title' => 'Local'], 'Ajouter la tâche « Local »');
        $address = array_key_first($this->held);
        $this->held[$address] = $task + $this->held[$address];
        $changed = $this->acts('PATCH', $address, ['title' => 'Local de Thiès', 'due_at' => '2026-02-01'], 'Renommer');

        $rows = $this->journal->of($this->workspace, $this->person)['data'];
        self::assertSame(['Renommer', 'Ajouter la tâche « Local »'], array_column($rows, 'what'), 'the latest first');
        self::assertSame([true, true], array_column($rows, 'can_undo'));
        self::assertStringNotContainsString('undo', json_encode($changed['payload']['result']), 'not told to the Agent');

        $back = $this->undo($changed);
        self::assertSame(['undone', false], [$back['status'], $back['can_undo']]);
        self::assertSame('Local', $this->held[$address]['title']);
        self::assertSame('2026-01-01T00:00:00+00:00', $this->held[$address]['due_at'], 'a date is written as a text');
        $this->undo($made);
        self::assertSame([], $this->held);
        self::assertStringContainsString('« Local »', $this->journal->undone($this->store->get($made['parent_id'])));
    }

    public function testWhatSomeoneChangedSinceStaysAsTheyLeftIt(): void
    {
        $this->held[self::FOLDER] = ['id' => 'f', 'name' => 'Ventes', 'tags' => ['a']];
        $changed = $this->acts('PATCH', self::FOLDER, ['name' => 'Ventes 2026'], 'Renommer le projet');
        $this->held[self::FOLDER]['name'] = 'Ventes de Thiès';
        try {
            $this->undo($changed);
            self::fail('Their name would be lost.');
        } catch (MissionException $error) {
            self::assertSame('undo_changed_since', $error->reason);
        }
        self::assertSame('Ventes de Thiès', $this->held[self::FOLDER]['name']);

        // A list, or a text corrected in place, has no simple way back: nothing is promised.
        $list = $this->acts('PATCH', self::FOLDER, ['tags' => ['b']], 'Changer les étiquettes');
        self::assertArrayNotHasKey('undo', $list['payload']);
        $text = $this->acts('PATCH', self::FOLDER, ['edits' => [['old_string' => 'a', 'new_string' => 'b']]], 'Corriger');
        self::assertArrayNotHasKey('undo', $text['payload']);
    }

    public function testAJournalIsReadAndTakenBackByWhoAskedForTheWorkAlone(): void
    {
        $this->held[self::FOLDER] = ['id' => 'f', 'name' => 'Ventes'];
        $changed = $this->acts('PATCH', self::FOLDER, ['name' => 'Ventes 2026'], 'Renommer le projet');
        $colleague = $this->newColleague('Zoe');
        self::assertSame([], $this->journal->of($this->workspace, $colleague)['data']);
        $this->expectExceptionMessage('operation_not_found');
        $this->journal->undo($changed['parent_id'], $changed['id'], $this->workspace, $colleague);
    }

    public function testTenLinesAreShownAtATimeEachSayingWhatItIsAbout(): void
    {
        $this->held[self::FOLDER] = ['id' => 'f', 'name' => 'Ventes'];
        $work = $this->acts('PATCH', self::FOLDER, ['name' => 'Ventes 0'], 'Renommer')['parent_id'];
        for ($nth = 1; $nth <= 12; ++$nth) {
            $payload = ['name' => MissionTools::DELIVERABLE, 'arguments' => ['filename' => "Devis $nth.docx"]];
            $of = [(string) $this->workspace->getId(), (string) $this->person->getId()];
            $this->store->create('operation', $of[0], $of[1], "made-$nth", $payload, $work, 'done');
        }
        $first = $this->journal->of($this->workspace, $this->person);
        self::assertCount(10, $first['data']);
        self::assertSame('Déposer un livrable : Devis 12.docx', $first['data'][0]['what']);
        $rest = $this->journal->of($this->workspace, $this->person, null, $first['next']);
        self::assertCount(3, $rest['data']);
        self::assertNull($rest['next']);
    }

    private function undo(array $action): array
    {
        return $this->journal->undo($action['parent_id'], $action['id'], $this->workspace, $this->person);
    }

    /** A change carried out as the engine asks for it, kept as the gateway keeps it. */
    private function acts(string $method, string $path, array $body, string $what): array
    {
        $mission = $this->store->ofConversation(
            (string) $this->conversation->getId(),
            (string) $this->workspace->getId(),
            (string) $this->person->getId(),
            1,
        )[0] ?? $this->give('Occupe-toi du projet.', ['authorization_mode' => AuthorizationMode::BYPASS]);
        $asked = ['method' => $method, 'path' => $path, 'body' => $body, 'what' => $what];
        $gateway = clone $this->gateway;
        (new \ReflectionProperty($gateway, 'tools'))->setValue($gateway, $this->tools);
        $result = $gateway->call($mission, MissionTools::WRITE, $asked, uniqid());
        self::assertSame('done', $result['status'], $this->store->get($result['operation_id'])['payload']['error_detail'] ?? '');

        return $this->store->get($result['operation_id']);
    }

    private function answer(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $body = json_decode((string) $request->getBody(), true) ?? [];
        $method = $request->getMethod();
        if ($method === 'POST') {
            $path = '/api/work-folder-tasks/01a1dab4-9467-71ed-b04c-000000000001';
            $this->held[$path] = ['id' => basename($path)] + $body;
        } elseif (!isset($this->held[$path])) {
            return new JsonResponse(null, 404);
        } elseif ($method === 'PATCH') {
            $this->held[$path] = array_replace($this->held[$path], $body);
        }
        $said = $this->held[$path];
        if ($method === 'DELETE') {
            unset($this->held[$path]);
        }

        return new JsonResponse($said);
    }
}
