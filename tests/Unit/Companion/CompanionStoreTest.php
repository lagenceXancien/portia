<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\Chat\ComputerTool;
use Companion\Infrastructure\CompanionReleases;
use Companion\Infrastructure\CompanionStore;
use Companion\Infrastructure\Listeners\ExpireComputerActions;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionAccountRequestHandler;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
use Tests\Support\RacingConnection;
use Tests\Support\RecordingLogger;
use Tests\Support\RecordingSignal;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/** Portia on the person's computer: linking, the token, and the queue the Chat and the computer share. */
final class CompanionStoreTest extends TestCase
{
    use CompanionDatabase;

    private Connection $db;
    private CompanionStore $store;
    private UserEntity $yves;
    private WorkspaceEntity $workspace;
    private RecordingSignal $signal;
    private FakePresence $presence;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->db = $this->companionDatabase();
        $this->yves = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $this->insertPerson($this->db, $this->yves);
        $this->db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);

        // What the database holds for the computer at the moment it is rung or cut off.
        $this->signal = new RecordingSignal(fn (string $device): array => [
            'actions' => (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM companion_action WHERE device_id = ?',
                [Uuid::fromString($device)->getBytes()],
                [ParameterType::BINARY]
            ),
            'linked' => (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM companion_device WHERE id = ?',
                [Uuid::fromString($device)->getBytes()],
                [ParameterType::BINARY]
            ),
        ]);
        $this->presence = new FakePresence();
        $this->logger = new RecordingLogger();
        $this->store = new CompanionStore($this->db, $this->signal, $this->presence, $this->logger);
    }

    public function testATokenIsHandedOverOnceAfterTheCodeIsConfirmed(): void
    {
        $pairing = $this->store->createPairing('PC-YVES', 'windows', '0.1.0');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $pairing['code']);
        $this->assertSame('pending', $this->store->claimPairing($pairing['id'], $pairing['secret'])['status']);
        $this->assertSame('PC-YVES', $this->store->pendingPairing(strtolower(str_replace('-', '', $pairing['code'])))['name']);

        $this->assertSame('expired', $this->store->claimPairing($pairing['id'], 'not-the-secret')['status']);
        $this->assertTrue($this->store->decidePairing($pairing['code'], $this->yves, true));
        $this->assertFalse($this->store->decidePairing($pairing['code'], $this->yves, false), 'a decided code cannot be decided again');

        $claim = $this->store->claimPairing($pairing['id'], $pairing['secret']);
        $this->assertSame('approved', $claim['status']);
        $this->assertStringStartsWith('pc_', $claim['token']);
        $this->assertSame('Yves S.', $claim['account']['name']);
        $this->assertSame('expired', $this->store->claimPairing($pairing['id'], $pairing['secret'])['status'], 'the token is given once');

        $this->assertNotNull($this->store->deviceByToken($claim['token']));
        $this->assertNull($this->store->deviceByToken('pc_' . str_repeat('0', 64)));
        $this->assertCount(1, $this->store->devicesOf($this->yves));
    }

    public function testARefusedCodeGivesNoToken(): void
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.1.0');
        $this->store->decidePairing($pairing['code'], $this->yves, false);

        $this->assertSame(['status' => 'refused'], $this->store->claimPairing($pairing['id'], $pairing['secret']));
        $this->assertSame([], $this->store->devicesOf($this->yves));
    }

    public function testTheChatAndTheComputerShareOneQueue(): void
    {
        $device = $this->link();
        $this->store->hello($device, 'PC-YVES', '0.1.0', [['path' => 'C:\\Users\\Yves\\Clients', 'label' => 'Clients']]);
        $online = $this->store->onlineDeviceOf($this->yves);
        $this->assertNotNull($online);
        $this->assertSame('Clients', CompanionStore::folders($online)[0]['label']);

        $id = $this->store->enqueue($online, $this->workspace, $this->yves, 'Ranger les devis', 'list_folder', ['path' => 'C:\\Users\\Yves\\Clients']);
        $this->assertSame('pending', $this->store->outcome($id)['status']);

        $action = $this->store->claimNext($online);
        $this->assertSame('list_folder', $action['kind']);
        $this->assertNull($this->store->claimNext($online), 'an action is taken once');
        $this->assertSame('claimed', $this->store->outcome($id)['status']);

        $this->assertFalse($this->store->finish($online, $id, 'maybe', null, null), 'only done, refused or failed');
        $this->assertTrue($this->store->finish($online, $id, 'done', ['entries' => [['name' => 'devis.txt']]], null));
        $this->assertFalse($this->store->finish($online, $id, 'done', [], null), 'a result is written once');
        $this->assertSame(['status' => 'done', 'output' => ['entries' => [['name' => 'devis.txt']]], 'error' => null, 'taken' => true], $this->store->outcome($id));
    }

    public function testAnotherComputerCannotAnswerForThisOne(): void
    {
        $mine = $this->link();
        $other = $this->link();
        $id = $this->store->enqueue($mine, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\a.txt']);

        $this->assertNull($this->store->claimNext($other));
        $this->store->claimNext($mine);
        $this->assertFalse($this->store->finish($other, $id, 'done', ['content' => 'forged'], null));
    }

    public function testUnlinkingStopsTheTokenAndDropsTheQueue(): void
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.1.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);
        $token = $this->store->claimPairing($pairing['id'], $pairing['secret'])['token'];
        $device = $this->store->deviceByToken($token);
        $id = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);

        $this->store->forget($device['id']);

        $this->assertNull($this->store->deviceByToken($token));
        $this->assertSame('expired', $this->store->outcome($id)['status']);
    }

    public function testASuspendedPersonsComputerIsRefused(): void
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.1.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);
        $token = $this->store->claimPairing($pairing['id'], $pairing['secret'])['token'];
        $this->db->executeStatement('UPDATE user SET status = 0');

        $this->assertNull($this->store->deviceByToken($token));
    }

    public function testTheChatThatGaveUpLeavesNothingToRun(): void
    {
        $device = $this->link();
        $id = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir', 'cwd' => 'C:\\']);
        $this->store->abandon($id);

        $this->assertNull($this->store->claimNext($device));
    }

    public function testEveryApprovalIsGivenInPortiaWithTheChoicesItsKindAllows(): void
    {
        $device = $this->link();
        $write = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file',
            ['path' => 'C:\\note.txt', 'content' => 'Bonjour', 'summary' => 'Écrire note.txt'], 'conv-1');
        $command = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command',
            ['command' => 'Get-ChildItem', 'cwd' => 'C:\\', 'summary' => 'Lire les PDF'], 'conv-1');
        $bare = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command',
            ['command' => 'dir', 'cwd' => 'C:\\']);

        $this->assertSame([], $this->store->awaitingApproval($this->yves), 'nothing waits before the computer takes it');
        $taken = $this->store->claimNext($device);
        $this->assertSame('conv-1', $taken['conversation_id']);
        $this->store->claimNext($device);
        $this->store->claimNext($device);

        $waiting = $this->store->awaitingApproval($this->yves);
        $this->assertSame(['Écrire note.txt', 'Lire les PDF', ''], array_column($waiting, 'summary'));
        $this->assertSame([
            ['approved', 'always_folder', 'refused'],
            ['approved', 'conversation_hour', 'refused'],
            ['approved', 'refused'],
        ], array_column($waiting, 'choices'));
        $this->assertSame('Bonjour', $waiting[0]['preview']);

        $this->assertFalse($this->store->decide($this->yves, $write, 'conversation_hour'), 'a write is never granted for an hour');
        $this->assertFalse($this->store->decide($this->yves, $command, 'always_folder'), 'a command never gets a folder rule');
        $this->assertFalse($this->store->decide($this->yves, $bare, 'conversation_hour'), 'no conversation, no grant for it');
        $this->assertFalse($this->store->decide($this->yves, $write, 'whatever'));

        $this->assertTrue($this->store->decide($this->yves, $write, 'always_folder'));
        $this->assertFalse($this->store->decide($this->yves, $write, 'refused'), 'decided once');
        $this->assertSame('always_folder', $this->store->decisionFor($device, $write));
        $this->assertTrue($this->store->decide($this->yves, $command, 'conversation_hour'));
        $this->assertSame('conversation_hour', $this->store->decisionFor($device, $command));
        $this->assertSame([''], array_column($this->store->awaitingApproval($this->yves), 'summary'));
    }

    public function testPortiaAsksOnlyForWhatNeedsNoApprovalAndReadsBackItsOwn(): void
    {
        $device = $this->link();
        $this->assertNull($this->store->request($device, $this->workspace, $this->yves, 'run_command', ['command' => 'dir']));
        $this->assertNull($this->store->request($device, $this->workspace, $this->yves, 'write_file', ['path' => 'C:\\x']));

        $pick = $this->store->request($device, $this->workspace, $this->yves, 'pick_folder', []);
        $this->assertSame('pending', $this->store->outcomeFor($this->yves, $pick)['status']);
        $this->store->claimNext($device);
        $this->store->finish($device, $pick, 'done', ['path' => 'C:\\Devis', 'label' => 'Devis'], null);
        $this->assertSame('Devis', $this->store->outcomeFor($this->yves, $pick)['output']['label']);

        $other = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('Person'));
        $this->assertNull($this->store->outcomeFor($other, $pick), 'another person reads nothing of it');
    }

    public function testTheActivityShowsWhatTheChatDidAndWhatWasUndone(): void
    {
        $device = $this->link();
        $write = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file',
            ['path' => 'C:\\Devis\\note.txt', 'content' => 'x', 'summary' => 'Écrire la note']);
        $this->store->claimNext($device);
        $this->store->finish($device, $write, 'done', ['path' => 'C:\\Devis\\note.txt'], null);
        $this->store->request($device, $this->workspace, $this->yves, 'pick_folder', []);

        $activity = $this->store->activity($device);
        $this->assertCount(1, $activity, 'requests from Portia are not the Chat\'s activity');
        $this->assertSame(['Écrire la note', 'done', true], [$activity[0]['summary'], $activity[0]['status'], $activity[0]['undoable']]);

        $this->store->claimNext($device);
        $undo = $this->store->request($device, $this->workspace, $this->yves, 'undo', ['action_id' => $write]);
        $this->store->claimNext($device);
        $this->store->finish($device, $undo, 'done', ['restored' => true], null);
        $this->assertSame(['undone', false], [$this->store->activity($device)[0]['status'], $this->store->activity($device)[0]['undoable']]);
    }

    public function testAFolderIsAddedFromThePageAsClickedOrFromTheChatOnceApproved(): void
    {
        $device = $this->link();
        $page = $this->store->request($device, $this->workspace, $this->yves, 'add_folder', ['path' => 'C:\\Devis', 'confirmed' => false, 'extra' => 1]);
        $this->assertSame(['path' => 'C:\\Devis', 'confirmed' => true], json_decode((string) $this->store->claimNext($device)['params'], true),
            'the click on the page is the approval, and nothing else rides along');
        $this->assertSame([], $this->store->awaitingApproval($this->yves), 'a page request needs no card');
        $this->assertNotNull($page);

        $chat = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'add_folder', ['path' => 'C:\\Factures', 'summary' => 'Travailler dans Factures']);
        $this->store->claimNext($device);
        $this->assertSame([['approved', 'refused']], array_column($this->store->awaitingApproval($this->yves), 'choices'));
        $this->assertFalse($this->store->decide($this->yves, $chat, 'always_folder'));
        $this->assertTrue($this->store->decide($this->yves, $chat, 'approved'));
    }

    public function testAProjectOnlyFilesWhatTheComputerAuthorized(): void
    {
        $device = ['folders' => json_encode(['folders' => [['path' => 'C:\\Users\\Yves\\Devis', 'label' => 'Devis']]])];

        $this->assertTrue(CompanionStore::covers($device, 'C:\\Users\\Yves\\Devis'));
        $this->assertTrue(CompanionStore::covers($device, 'c:\\users\\yves\\devis\\2026\\'));
        $this->assertTrue(CompanionStore::covers($device, 'C:/Users/Yves/Devis/2026'));
        $this->assertFalse(CompanionStore::covers($device, 'C:\\Users\\Yves\\DevisBis'), 'a neighbour with a longer name is not inside');
        $this->assertFalse(CompanionStore::covers($device, 'C:\\Users\\Yves'));
    }

    public function testTheComputerTellsItsUsualFolders(): void
    {
        $device = $this->link();
        $this->store->hello($device, 'PC', '0.4.0', [], [], [['path' => 'C:\\Users\\yves\\Documents', 'label' => 'Documents']]);
        $this->assertSame('Documents', CompanionStore::places($this->store->onlineDeviceOf($this->yves))[0]['label']);
    }

    public function testRulesTravelWithTheFoldersAndAnOldListStillReads(): void
    {
        $device = $this->link();
        $this->assertSame([], CompanionStore::folders($device), 'an older app sent a plain list');
        $this->store->hello($device, 'PC', '0.3.0', [['path' => 'C:\\Devis', 'label' => 'Devis']], [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $fresh = $this->store->onlineDeviceOf($this->yves);
        $this->assertSame('Devis', CompanionStore::folders($fresh)[0]['label']);
        $this->assertSame('Devis', CompanionStore::rules($fresh)[0]['label']);
        $this->assertSame([], CompanionStore::rules(['folders' => '[{"path":"C:\\\\a","label":"a"}]']));
    }

    public function testSomeoneElseCannotApproveMyWrite(): void
    {
        $device = $this->link();
        $write = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\a.txt', 'content' => 'x']);
        $this->store->claimNext($device);
        $other = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('Person'));

        $this->assertFalse($this->store->decide($other, $write, 'approved'));
        $this->assertSame([], $this->store->awaitingApproval($other));
        $this->assertNull($this->store->decisionFor($this->link(), $write), 'another computer reads nothing of it');
    }

    public function testEachActionRingsItsComputerOnceItIsStored(): void
    {
        $mine = $this->link();
        $other = $this->link();
        $channel = 'device:' . Uuid::fromBytes($mine['id'])->toString();

        $this->store->enqueue($mine, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);
        $this->assertSame([['ring', $channel, 'jobs', ['actions' => 1, 'linked' => 1]]], $this->signal->calls,
            'exactly its own channel, once, and the action is already there to be read');

        // « My computers » asks through the same queue.
        $this->store->request($mine, $this->workspace, $this->yves, 'pick_folder', []);
        $this->assertSame(['ring', $channel, 'jobs', ['actions' => 2, 'linked' => 1]], $this->signal->calls[1]);
        $this->assertCount(2, $this->signal->calls, 'the other computer is never rung');
        $this->assertNotSame($channel, 'device:' . Uuid::fromBytes($other['id'])->toString());
    }

    public function testAnAnswerGivenInPortiaRingsTheComputerOnceItIsStored(): void
    {
        $device = $this->link();
        $other = $this->link();
        $write = $this->waitingWrite($device);
        // What the database holds for the computer's action at the moment it is rung.
        $signal = new RecordingSignal(fn (string $id): mixed => $this->db->fetchOne(
            'SELECT decision FROM companion_action WHERE device_id = ?',
            [Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY]
        ));
        $store = new CompanionStore($this->db, $signal, $this->presence, $this->logger);
        $someone = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('Person'));

        $this->assertFalse($store->decide($someone, $write, 'approved'));
        $this->assertFalse($store->decide($this->yves, $write, 'conversation_hour'));
        $this->assertSame([], $signal->calls, 'nothing was decided: nobody is rung');

        $this->assertTrue($store->decide($this->yves, $write, 'always_folder'));
        $this->assertSame(
            [
                ['ring', 'device:' . Uuid::fromBytes($device['id'])->toString(), 'jobs', 'always_folder'],
                // Then its person: their other screens fold the card, a parked turn shows the action running.
                ['ring', 'user:' . $this->yves->getId()->getValue()->toString(), 'jobs', false],
            ],
            $signal->calls,
            'its own computer, once, and the answer is already there to be read'
        );
        $this->assertFalse($store->decide($this->yves, $write, 'refused'));
        $this->assertCount(2, $signal->calls, 'an answer already given rings nobody');
        $this->assertNotSame($device['id'], $other['id']);
    }

    public function testAnAnswerTheDatabaseDidNotStoreRingsNobody(): void
    {
        $device = $this->link();
        $write = $this->waitingWrite($device);
        $this->signal->calls = [];
        // The action is still waiting when read, but the update changes nothing (another answer won the race).
        $this->db->executeStatement(
            'CREATE TRIGGER lost BEFORE UPDATE OF decision ON companion_action BEGIN SELECT RAISE(IGNORE); END'
        );

        $this->assertFalse($this->store->decide($this->yves, $write, 'approved'));
        $this->assertSame([], $this->signal->calls);
    }

    public function testARingInsideATransactionLeavesAWarning(): void
    {
        $device = $this->link();
        $write = $this->waitingWrite($device);
        $this->store->decide($this->yves, $write, 'approved');
        $this->assertSame([], $this->logger->records, 'no transaction, nothing to say');
        $warning = [
            'level' => 'warning',
            'message' => 'Computers: a computer is rung inside a transaction, before what it reads is committed.',
            'context' => [],
        ];

        $this->db->beginTransaction();
        $command = $this->store->enqueue(
            $device,
            $this->workspace,
            $this->yves,
            'Chat',
            'run_command',
            ['command' => 'dir'],
        );
        $this->assertSame([$warning], $this->logger->records);
        // The write rang its computer, then its person when taken, then both when answered; the command its computer.
        $this->assertCount(5, $this->signal->calls, 'the computer is still rung');
        $this->store->claimNext($device);
        $this->assertTrue($this->store->decide($this->yves, $command, 'approved'));
        $this->db->commit();

        $person = [
            'level' => 'warning',
            'message' => 'Computers: a person is rung inside a transaction, before what they read is committed.',
            'context' => [],
        ];
        $this->assertSame([$warning, $person, $warning, $person], $this->logger->records);
        $this->assertCount(8, $this->signal->calls);
    }
    public function testARequestThePageRefusesRingsNobody(): void
    {
        $device = $this->link();
        $this->assertNull($this->store->request($device, $this->workspace, $this->yves, 'run_command', ['command' => 'dir']));

        $this->assertSame([], $this->signal->calls);
    }

    public function testAnUnlinkedComputerIsCutOffOnceItIsGone(): void
    {
        $device = $this->link();
        $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);
        $this->signal->calls = [];

        $this->store->forget($device['id']);

        $this->assertSame(
            [['disconnect', 'device:' . Uuid::fromBytes($device['id'])->toString(), null, ['actions' => 0, 'linked' => 0]]],
            $this->signal->calls,
            'the subscriber the event server knows, after its rows are deleted'
        );
    }

    public function testAComputerThatAskedLatelyIsOnlineWithoutAskingTheEventServer(): void
    {
        $device = $this->link();
        $project = $this->project($device);

        $this->assertSame($device['id'], $this->store->onlineDeviceOf($this->yves)['id']);
        $this->assertTrue($this->store->devicesOf($this->yves)[0]['online']);
        $this->assertSame([[true, true], [true, true]], array_map(
            fn (array $f): array => [$f['online'], $f['available']],
            $this->store->projectFolders($this->yves, $project)
        ));
        $this->assertSame([], $this->presence->asked);
    }

    public function testAComputerThatListensIsOnlineThoughItHasNotAskedForALongTime(): void
    {
        $device = $this->link();
        $project = $this->project($device);
        $this->stale($device);
        $channel = 'device:' . Uuid::fromBytes($device['id'])->toString();
        $this->presence->present = [$channel];

        $this->assertSame($device['id'], $this->store->onlineDeviceOf($this->yves)['id']);
        $this->assertTrue($this->store->devicesOf($this->yves)[0]['online']);
        $folders = $this->store->projectFolders($this->yves, $project);
        $this->assertSame([[true, true], [true, true]], array_map(fn (array $f): array => [$f['online'], $f['available']], $folders));
        $this->assertSame([$channel, $channel, $channel], $this->presence->asked, 'two folders of one computer: asked once');
    }

    public function testAComputerThatNeitherAskedNorListensIsOffline(): void
    {
        $device = $this->link();
        $project = $this->project($device);
        $this->stale($device);
        $this->presence->present = ['device:' . Uuid::uuid4()->toString()];

        $this->assertNull($this->store->onlineDeviceOf($this->yves));
        $this->assertFalse($this->store->devicesOf($this->yves)[0]['online']);
        $this->assertSame([[false, false], [false, false]], array_map(
            fn (array $f): array => [$f['online'], $f['available']],
            $this->store->projectFolders($this->yves, $project)
        ));
    }

    public function testTheChatPrefersTheComputerThatAskedLatelyAndOtherwiseOneThatListens(): void
    {
        $listening = $this->link();
        $this->stale($listening);
        $this->presence->present = ['device:' . Uuid::fromBytes($listening['id'])->toString()];
        $polling = $this->link();

        $this->assertSame($polling['id'], $this->store->onlineDeviceOf($this->yves)['id']);
        $this->assertSame([], $this->presence->asked);

        $this->stale($polling);
        $this->assertSame($listening['id'], $this->store->onlineDeviceOf($this->yves)['id']);
    }

    public function testListeningIsNotAskingForWork(): void
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.6.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);
        $claim = $this->store->claimPairing($pairing['id'], $pairing['secret']);
        $this->db->executeStatement("UPDATE companion_device SET last_seen_at = '2020-01-01 00:00:00'");

        $this->assertSame($claim['device']['id'], $this->store->linkedDeviceId($claim['token']));
        $this->assertTrue($this->store->isLinked($claim['device']['id']));
        $this->assertSame('2020-01-01 00:00:00', $this->db->fetchOne('SELECT last_seen_at FROM companion_device'));
    }

    public function testAnActionThatCouldNotBeStoredRingsNobody(): void
    {
        $device = $this->link();
        // No probe: it would read the dropped table and hide a ring behind its own failure.
        $signal = new RecordingSignal();
        $store = new CompanionStore($this->db, $signal, $this->presence, $this->logger);
        $this->db->executeStatement('DROP TABLE companion_action');

        try {
            $store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);
            $this->fail('the insert should have failed');
        } catch (DatabaseException) {
        }

        $this->assertSame([], $signal->calls, 'rung for nothing: the computer would read an empty queue');
    }

    public function testAFolderJustFiledShowsItsListeningComputerOnline(): void
    {
        $device = $this->link();
        $this->store->hello($device, 'PC', '0.6.0', [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $this->stale($device);
        $channel = 'device:' . Uuid::fromBytes($device['id'])->toString();
        $this->presence->present = [$channel];
        $project = Uuid::uuid4();
        $this->db->insert(
            'work_folder',
            ['id' => $project->getBytes(), 'name' => 'Clients'],
            ['id' => ParameterType::BINARY],
        );
        $deviceId = Uuid::fromBytes($device['id'])->toString();

        $filed = $this->store->fileInProject($this->yves, $project->toString(), $deviceId, 'C:\\Devis');
        $again = $this->store->fileInProject($this->yves, $project->toString(), $deviceId, 'C:\\Devis');

        $this->assertTrue($filed['created']);
        $this->assertSame([true, true], [$filed['folder']['online'], $filed['folder']['available']]);
        $this->assertFalse($again['created']);
        $this->assertTrue($again['folder']['online'], 'the folder already filed reads the same computer');
        $this->assertSame([$channel, $channel], $this->presence->asked);
    }

    public function testAResultRingsItsPersonOnceItIsStored(): void
    {
        $device = $this->link();
        // What the database holds for the parked action at the moment anyone is rung.
        $signal = new RecordingSignal(fn (): mixed => $this->db->fetchOne("SELECT status FROM companion_action WHERE message_id = 'm-1'"));
        $store = new CompanionStore($this->db, $signal, $this->presence, $this->logger);
        $id = $this->parkedWrite($store, $device);
        $person = 'user:' . $this->yves->getId()->getValue()->toString();
        $signal->calls = [];

        $this->assertTrue($store->finish($device, $id, 'done', ['written' => true], null));
        $this->assertSame([['ring', $person, 'jobs', 'done']], $signal->calls, 'its person, once, and the result is already there');

        $this->assertFalse($store->finish($device, $id, 'done', ['written' => false], null));
        $this->assertFalse($store->finish($device, $id, 'failed', null, 'late'));
        $this->assertCount(1, $signal->calls, 'a result already written rings nobody');
    }

    public function testAResultTheDatabaseRefusedRingsNobody(): void
    {
        $device = $this->link();
        $id = $this->parkedWrite($this->store, $device);
        $this->signal->calls = [];

        $this->assertFalse($this->store->finish($this->link(), $id, 'done', [], null), 'another computer');
        $this->assertFalse($this->store->finish($device, $id, 'maybe', [], null), 'not a result');
        $this->store->abandon($id);
        $this->assertFalse($this->store->finish($device, $id, 'done', [], null), 'given up meanwhile');
        $this->assertSame([], $this->signal->calls);
    }

    public function testTakingAWriteRingsItsPersonAndTakingAReadDoesNot(): void
    {
        $device = $this->link();
        $person = 'user:' . $this->yves->getId()->getValue()->toString();
        $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\a.txt']);
        $this->store->claimNext($device);
        $this->assertNotContains($person, array_column($this->signal->calls, 1), 'a read waits for no card');

        $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir']);
        $this->signal->calls = [];
        $this->store->claimNext($device);
        $this->assertSame([['ring', $person, 'jobs', ['actions' => 0, 'linked' => 0]]], $this->signal->calls, 'the card appears');
        $this->assertNotNull($this->db->fetchOne("SELECT claimed_at FROM companion_action WHERE kind = 'run_command'"));
    }

    public function testWhatNobodyFinishedIsGivenUpOnceAndWakesItsTurn(): void
    {
        $device = $this->link();
        $old = $this->parkedWrite($this->store, $device, 'm-old');
        $running = $this->parkedWrite($this->store, $device, 'm-running');
        $pending = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\b.txt'], 'c', 'm-pending', 'call-2');
        $read = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\c.txt']);
        $fresh = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\d.txt']);
        $this->age($old, created: 600, claimed: 480);
        // Taken a minute ago, though asked ten minutes ago (it queued behind a long command): still running.
        $this->age($running, created: 600, claimed: 60);
        $this->age($pending, created: 360);
        $this->age($read, created: 400);
        $this->signal->calls = [];

        $this->assertSame(3, $this->store->expireStale());
        $status = fn (string $id): string => $this->store->outcome($id)['status'];
        $this->assertSame(['expired', 'expired', 'claimed', 'expired', 'pending'], array_map($status, [$old, $pending, $running, $read, $fresh]));
        $person = 'user:' . $this->yves->getId()->getValue()->toString();
        $this->assertSame([$person, $person], array_column($this->signal->calls, 1), 'each parked turn once; the read nobody parked on rings nobody');

        $this->assertSame(0, $this->store->expireStale(), 'a second pass finds nothing');
        $this->assertCount(2, $this->signal->calls);
    }

    /**
     * At most once (PR 8): two claims at once for one computer (its stream drain and an older app's long poll, or two
     * copies of the app on one token) find the same waiting action; exactly one of them takes it.
     */
    public function testTwoClaimsAtOnceNeverBothTakeOneAction(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'companion');
        try {
            $this->companionDatabase($path)->close();
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path, 'wrapperClass' => RacingConnection::class]);
            $this->insertPerson($db, $this->yves);
            $db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
            $signal = new RecordingSignal();
            $store = new CompanionStore($db, $signal, new FakePresence(), new NullLogger());
            $pairing = $store->createPairing('PC', 'windows', '0.6.0');
            $store->decidePairing($pairing['code'], $this->yves, true);
            $device = $store->deviceByToken($store->claimPairing($pairing['id'], $pairing['secret'])['token']);
            $id = $store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir', 'cwd' => 'C:\\']);
            $signal->calls = [];

            // The second claim runs whole between the first one's read and its write.
            assert($db instanceof RacingConnection);
            $second = null;
            $db->before = "SET status = 'claimed'";
            $db->race = function () use ($store, $device, &$second): void {
                $second = $store->claimNext($device);
            };
            $first = $store->claimNext($device);

            $winners = array_values(array_filter([$first, $second]));
            $this->assertCount(1, $winners, 'exactly one claim takes it');
            $this->assertSame($id, Uuid::fromBytes($winners[0]['id'])->toString());
            $person = 'user:' . $this->yves->getId()->getValue()->toString();
            $this->assertCount(1, array_filter($signal->calls, fn (array $call): bool => $call[1] === $person), 'its card rung once');
            $db->close();
        } finally {
            @unlink($path);
        }
    }

    /**
     * At most once (PR 8): an action the computer took is never handed out again, also once the app restarted (a new
     * hello, then a new claim); only its result can still land.
     */
    public function testATakenActionIsNeverHandedOutAgainEvenAfterTheAppRestarts(): void
    {
        $device = $this->link();
        $taken = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir', 'cwd' => 'C:\\']);
        $this->assertSame($taken, Uuid::fromBytes($this->store->claimNext($device)['id'])->toString());

        // The app restarts: it says hello, then asks for work.
        $this->store->hello($device, 'PC', '0.6.0', []);
        $this->assertNull($this->store->claimNext($device), 'what it took before is not handed out again');
        $next = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'list_folder', ['path' => 'C:\\']);
        $this->assertSame($next, Uuid::fromBytes($this->store->claimNext($device)['id'])->toString(), 'new work still comes');
        $this->assertNull($this->store->claimNext($device));

        $this->assertSame('claimed', $this->store->outcome($taken)['status']);
        $this->assertTrue($this->store->finish($device, $taken, 'done', ['exit_code' => 0], null), 'its result still lands, once');
    }

    /**
     * At most once (PR 8): the cron gives up what nobody collected after PENDING_SECONDS and what the computer took
     * and never finished after CLAIMED_SECONDS, whether a Chat turn waits for it or it came from « My computers ».
     */
    public function testTheCronGivesUpEachActionAfterItsOwnDelayChatOrMyComputers(): void
    {
        $device = $this->link();
        $chat = fn (string $message): string => $this->store->enqueue(
            $device,
            $this->workspace,
            $this->yves,
            'Chat',
            'run_command',
            ['command' => 'dir', 'cwd' => 'C:\\'],
            'c',
            $message,
            'call-1'
        );
        $page = fn (): string => (string) $this->store->request($device, $this->workspace, $this->yves, 'list_folder', ['path' => 'C:\\']);
        $cases = [
            'chat pending, just in time' => [$chat('m-1'), CompanionStore::PENDING_SECONDS - 20, null, 'pending'],
            'chat pending, too late' => [$chat('m-2'), CompanionStore::PENDING_SECONDS + 20, null, 'expired'],
            'chat taken, just in time' => [$chat('m-3'), 900, CompanionStore::CLAIMED_SECONDS - 20, 'claimed'],
            'chat taken, too late' => [$chat('m-4'), 900, CompanionStore::CLAIMED_SECONDS + 20, 'expired'],
            'page pending, just in time' => [$page(), CompanionStore::PENDING_SECONDS - 20, null, 'pending'],
            'page pending, too late' => [$page(), CompanionStore::PENDING_SECONDS + 20, null, 'expired'],
            'page taken, just in time' => [$page(), 900, CompanionStore::CLAIMED_SECONDS - 20, 'claimed'],
            'page taken, too late' => [$page(), 900, CompanionStore::CLAIMED_SECONDS + 20, 'expired'],
        ];
        foreach ($cases as [$id, $created, $claimed]) {
            if ($claimed !== null) {
                $this->db->executeStatement("UPDATE companion_action SET status = 'claimed' WHERE id = ?", [Uuid::fromString($id)->getBytes()], [ParameterType::BINARY]);
            }
            $this->age($id, created: $created, claimed: $claimed);
        }

        (new ExpireComputerActions($this->store, new NullLogger()))(new CronEvent());

        foreach ($cases as $case => [$id, , , $status]) {
            $this->assertSame($status, $this->store->outcome($id)['status'], $case);
        }
    }

    /** At most once (PR 8): a result that comes back after its action was given up is refused, and rings nobody. */
    public function testAResultAfterTheExpiryIsRefusedAndRingsNobody(): void
    {
        $device = $this->link();
        $id = $this->parkedWrite($this->store, $device);
        $this->age($id, created: 900, claimed: CompanionStore::CLAIMED_SECONDS + 20);
        $this->assertSame(1, $this->store->expireStale());
        $this->signal->calls = [];

        $this->assertFalse($this->store->finish($device, $id, 'done', ['written' => true], null));
        $this->assertSame('expired', $this->store->outcome($id)['status']);
        $this->assertSame([], $this->signal->calls);
    }

    /** Stopping an action already given up changes nothing, and never says the computer had it. */
    public function testStoppingAnActionAlreadyGivenUpSaysItIsOver(): void
    {
        $device = $this->link();
        $id = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir', 'cwd' => 'C:\\'], 'c', 'm-1', 'call-1');
        $this->age($id, created: CompanionStore::PENDING_SECONDS + 20);
        $this->assertSame(1, $this->store->expireStale());

        $this->assertSame(CompanionStore::STOP_FINISHED, $this->store->stopWaiting($id));
    }

    /**
     * Why CLAIMED_SECONDS is 420 (PR 8, « une action au plus une fois »): what the computer took may still answer
     * after its approval (APPROVAL_TIMEOUT, 120 s in app.rs), the command (COMMAND_TIMEOUT, 120 s in actions.rs), its
     * forced stop (taskkill 10 s, then 5 s for each of the two outputs) and the waits between the 8 tries to deliver
     * its result (1+2+4+8+16+30+30+30 = 121 s in app.rs). Shorter, and a result the computer is still sending in an
     * ordinary case would be refused as late.
     */
    public function testATakenActionIsGivenUpOnlyOnceTheComputerCanNoLongerAnswer(): void
    {
        $app = (string) file_get_contents(__DIR__ . '/../../../tools/companion/src-tauri/src/app.rs');
        $actions = (string) file_get_contents(__DIR__ . '/../../../tools/companion/src-tauri/src/actions.rs');
        $this->assertStringContainsString('const APPROVAL_TIMEOUT: Duration = Duration::from_secs(120);', $app);
        $this->assertStringContainsString('pub const COMMAND_TIMEOUT: Duration = Duration::from_secs(120);', $actions);
        $this->assertStringContainsString('let _ = tokio::time::timeout(Duration::from_secs(10), kill.status()).await;', $actions);
        $this->assertStringContainsString('let grace = Duration::from_secs(5);', $actions);
        $this->assertStringContainsString('for _ in 0..8 {', $app);
        $this->assertStringContainsString('wait = (wait * 2).min(30);', $app);

        $retries = 0;
        for ($try = 0, $wait = 1; $try < 8; $try++, $wait = min($wait * 2, 30)) {
            $retries += $wait;
        }
        $this->assertSame(121, $retries);
        $this->assertSame(CompanionStore::APPROVAL_SECONDS, 120, 'the approval Portia shows lasts as long as the one the computer waits for');

        $this->assertGreaterThanOrEqual(120 + 120 + 10 + 2 * 5 + $retries, CompanionStore::CLAIMED_SECONDS);
    }

    public function testAnExpiryPassIsBounded(): void
    {
        $device = $this->link();
        for ($i = 0; $i < CompanionStore::EXPIRE_BATCH + 3; $i++) {
            $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\' . $i]);
        }
        $this->db->executeStatement("UPDATE companion_action SET created_at = '2020-01-01 00:00:00'");

        $this->assertSame(CompanionStore::EXPIRE_BATCH, $this->store->expireStale());
        $this->assertSame(3, $this->store->expireStale());
    }

    public function testAnActionFinishedBetweenTheReadAndTheExpiryStaysFinished(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'companion');
        try {
            $this->companionDatabase($path)->close();
            $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path, 'wrapperClass' => RacingConnection::class]);
            $this->insertPerson($db, $this->yves);
            $db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
            $signal = new RecordingSignal();
            $store = new CompanionStore($db, $signal, new FakePresence(), new NullLogger());
            $pairing = $store->createPairing('PC', 'windows', '0.6.0');
            $store->decidePairing($pairing['code'], $this->yves, true);
            $device = $store->deviceByToken($store->claimPairing($pairing['id'], $pairing['secret'])['token']);
            $id = $this->parkedWrite($store, $device);
            $db->executeStatement("UPDATE companion_action SET created_at = '2020-01-01 00:00:00', claimed_at = '2020-01-01 00:00:00'");
            $signal->calls = [];

            // The computer's result lands after the expiry read the action as taken, before it gives it up.
            assert($db instanceof RacingConnection);
            $db->before = "SET status = 'expired'";
            $db->race = function () use ($store, $device, $id): void {
                $this->assertTrue($store->finish($device, $id, 'done', ['written' => true], null));
            };

            $this->assertSame(0, $store->expireStale(), 'nothing given up');
            $this->assertSame('done', $store->outcome($id)['status'], 'the result stands');
            $person = 'user:' . $this->yves->getId()->getValue()->toString();
            $this->assertSame([$person], array_column($signal->calls, 1), 'rung once, by the result');
            $db->close();
        } finally {
            @unlink($path);
        }
    }

    public function testAParkedActionIsReadOnlyByItsPersonInItsWorkspace(): void
    {
        $device = $this->link();
        $message = Uuid::uuid4()->toString();
        $id = $this->parkedWrite($this->store, $device, $message);
        $someone = new UserEntity(new Email('other@example.test'), new FirstName('Other'), new LastName('Person'));
        $elsewhere = new WorkspaceEntity($this->yves, new Name('Ailleurs'));

        $this->assertSame(['id' => $id, 'kind' => 'write_file', 'status' => 'claimed', 'decision' => null], $this->store->actionOfMessage($this->yves, $this->workspace, $message));
        $this->assertNull($this->store->actionOfMessage($someone, $this->workspace, $message));
        $this->assertNull($this->store->actionOfMessage($this->yves, $elsewhere, $message));
        $this->assertNull($this->store->actionOfMessage($this->yves, $this->workspace, Uuid::uuid4()->toString()));
    }

    public function testReadingAParkedActionGivesItUpWhenNobodyFinishedIt(): void
    {
        $device = $this->link();
        $message = Uuid::uuid4()->toString();
        $id = $this->parkedWrite($this->store, $device, $message);
        $this->age($id, created: 600, claimed: 500);

        $this->assertSame('expired', $this->store->actionOfMessage($this->yves, $this->workspace, $message)['status']);
    }

    public function testStoppingWaitingDropsOnlyWhatTheComputerHasNotTaken(): void
    {
        $device = $this->link();
        $deviceChannel = 'device:' . Uuid::fromBytes($device['id'])->toString();

        // Not taken yet: dropped, and the computer will never see it.
        $waiting = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\a.txt'], Uuid::uuid4()->toString(), 'm-0', 'call-1');
        $this->signal->calls = [];
        $this->assertSame(CompanionStore::STOP_DROPPED, $this->store->stopWaiting($waiting));
        $this->assertSame('expired', $this->store->outcome($waiting)['status']);
        $this->assertSame([$deviceChannel], array_column($this->signal->calls, 1));

        // Taken, no decision (an approval still asked, or a write one of the person's rules covers): it stays taken so
        // its result lands, and an approval is refused so nothing is allowed after the turn moved on.
        $id = $this->parkedWrite($this->store, $device);
        $this->signal->calls = [];
        $this->assertSame(CompanionStore::STOP_TAKEN, $this->store->stopWaiting($id));
        $this->assertSame(['claimed', 'refused'], [$this->store->outcome($id)['status'], $this->store->decisionFor($device, $id)]);
        $this->assertSame([$deviceChannel], array_column($this->signal->calls, 1), 'the computer reads the refusal');
        $this->assertTrue($this->store->finish($device, $id, 'done', ['written' => true], null), 'a write a rule covered still lands');

        // Taken and approved: left to the computer, nothing changes, nobody is rung.
        $approved = $this->parkedWrite($this->store, $device, 'm-3');
        $this->store->decide($this->yves, $approved, 'approved');
        $this->signal->calls = [];
        $this->assertSame(CompanionStore::STOP_TAKEN, $this->store->stopWaiting($approved));
        $this->assertSame(['claimed', 'approved'], [$this->store->outcome($approved)['status'], $this->store->decisionFor($device, $approved)]);
        $this->assertSame([], $this->signal->calls);

        // Taken and refused: the computer will not do it, so it is dropped like one not taken.
        $refused = $this->parkedWrite($this->store, $device, 'm-4');
        $this->store->decide($this->yves, $refused, 'refused');
        $this->assertSame(CompanionStore::STOP_DROPPED, $this->store->stopWaiting($refused));

        $done = $this->parkedWrite($this->store, $device, 'm-2');
        $this->store->decide($this->yves, $done, 'approved');
        $this->store->finish($device, $done, 'done', ['written' => true], null);
        $this->signal->calls = [];
        $this->assertSame(CompanionStore::STOP_FINISHED, $this->store->stopWaiting($done), 'finished: nothing to stop');
        $this->assertSame(['done', 'approved'], [$this->store->outcome($done)['status'], $this->store->decisionFor($device, $done)]);
        $this->assertSame([], $this->signal->calls);
    }

    /**
     * The computer went offline while it waited for an approval (Sana, 15/12: the app closed under a card). It will
     * not read the refusal, and it did nothing: the action ends refused at once, and the parked turn is rung.
     */
    public function testARefusalAnOfflineComputerCannotReadEndsTheActionAtOnce(): void
    {
        $device = $this->link();
        $id = $this->parkedWrite($this->store, $device);
        $this->stale($device);
        $this->signal->calls = [];

        $this->assertTrue($this->store->decide($this->yves, $id, 'refused'));

        $outcome = $this->store->outcome($id);
        $this->assertSame(['refused', CompanionStore::REFUSED_IN_PORTIA, false], [$outcome['status'], $outcome['error'], $outcome['taken']]);
        $this->assertSame(
            ['device:' . Uuid::fromBytes($device['id'])->toString(), 'user:' . $this->yves->getId()->getValue()->toString()],
            array_column($this->signal->calls, 1),
            'the parked turn is rung, once its refusal is stored'
        );
        $this->assertFalse($this->store->finish($device, $id, 'done', [], null), 'the computer coming back has nothing left to finish');

        $folder = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'add_folder', ['path' => 'C:\\Devis']);
        $this->store->claimNext($device);
        $this->stale($device);
        $this->store->decide($this->yves, $folder, 'refused');
        $this->assertSame('refused', $this->store->outcome($folder)['status'], 'a folder is only ever added on an approval');
    }

    /**
     * Past the approval's two minutes, a computer that went away will not answer: its action ends as « connection
     * cut » at the next pass, not CLAIMED_SECONDS after it was taken (Sana, 16/12).
     */
    public function testAnActionWhoseComputerWentAwayEndsPastTheApprovalsTwoMinutes(): void
    {
        $device = $this->link();
        $gone = $this->parkedWrite($this->store, $device);
        $this->age($gone, 140, 140);
        $early = $this->parkedWrite($this->store, $device, 'm-2');
        $this->age($early, 100, 100);
        $command = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir'], null, 'm-3', 'call-1');
        $this->store->claimNext($device);
        $this->age($command, 140, 140);
        $this->stale($device);
        $this->signal->calls = [];

        $this->assertSame(1, $this->store->expireStale());

        $outcome = $this->store->outcome($gone);
        $this->assertSame(['expired', CompanionStore::CONNECTION_LOST], [$outcome['status'], $outcome['error']]);
        $this->assertSame(ComputerTool::CONNECTION_LOST, ComputerTool::outcomeText($outcome), 'the model is told the connection was cut');
        $this->assertSame(['user:' . $this->yves->getId()->getValue()->toString()], array_column($this->signal->calls, 1), 'the parked turn is rung');
        $this->assertSame('claimed', $this->store->outcome($early)['status'], 'the two minutes are not over');
        $this->assertSame('claimed', $this->store->outcome($command)['status'], 'an approved command may still run its own two minutes');
        $this->assertFalse($this->store->finish($device, $gone, 'done', [], null), 'a result coming back later is refused');

        $this->age($command, 260, 260);
        $this->assertSame(1, $this->store->expireStale());
        $this->assertSame(CompanionStore::CONNECTION_LOST, $this->store->outcome($command)['error']);
    }

    /** A computer still there past the two minutes answers on its own (« nobody answered »): it is left to it. */
    public function testAnActionOfAComputerStillThereIsLeftToIt(): void
    {
        $device = $this->link();
        $seen = $this->parkedWrite($this->store, $device);
        $this->age($seen, 140, 140);
        $this->assertSame(0, $this->store->expireStale(), 'it asked for work lately');

        $this->stale($device);
        $this->presence->present = ['device:' . Uuid::fromBytes($device['id'])->toString()];
        $this->assertSame(0, $this->store->expireStale(), 'it listens on the event server');
        $this->assertSame('claimed', $this->store->outcome($seen)['status']);

        // Gone: a page that reads its own parked message ends it, and only that one.
        $this->presence->present = [];
        $this->assertSame(0, $this->store->expireStale(null, 'm-other'));
        $this->assertSame(1, $this->store->expireStale(null, 'm-1'));
        $this->assertSame(CompanionStore::CONNECTION_LOST, $this->store->outcome($seen)['error']);
    }

    /**
     * A computer's own pass ends only its actions; an action asked from « Mes ordinateurs » rings no Chat; one past the
     * seven minutes keeps « connection cut ».
     */
    public function testACutOffActionIsEndedOnceForItsOwnComputer(): void
    {
        $device = $this->link();
        $fromPage = $this->store->enqueue($device, $this->workspace, $this->yves, 'Mes ordinateurs', 'write_file', ['path' => 'C:\a.txt', 'content' => 'a']);
        $this->store->claimNext($device);
        $this->age($fromPage, 140, 140);
        $late = $this->parkedWrite($this->store, $device, 'm-2');
        $this->age($late, 500, 500);
        $this->stale($device);
        $this->signal->calls = [];

        $this->assertSame(0, $this->store->expireStale(random_bytes(16)), 'another computer has nothing to end');
        $this->assertSame(2, $this->store->expireStale($device['id']));

        $this->assertSame(CompanionStore::CONNECTION_LOST, $this->store->outcome($fromPage)['error']);
        $this->assertSame(CompanionStore::CONNECTION_LOST, $this->store->outcome($late)['error'], 'ended once, as « connection cut »');
        $this->assertSame(['user:' . $this->yves->getId()->getValue()->toString()], array_column($this->signal->calls, 1), 'only the parked turn is rung');
    }

    /** A computer still there reads the refusal and answers it itself, as before. */
    public function testARefusalAnOnlineComputerReadsIsLeftToIt(): void
    {
        $device = $this->link();
        $asking = $this->parkedWrite($this->store, $device);
        $this->store->decide($this->yves, $asking, 'refused');
        $this->assertSame('claimed', $this->store->outcome($asking)['status'], 'it asked for work lately');

        $listening = $this->parkedWrite($this->store, $device, 'm-2');
        $this->stale($device);
        $this->presence->present = ['device:' . Uuid::fromBytes($device['id'])->toString()];
        $this->store->decide($this->yves, $listening, 'refused');
        $this->assertSame('claimed', $this->store->outcome($listening)['status'], 'it listens on the event server');

        $approved = $this->parkedWrite($this->store, $device, 'm-3');
        $this->stale($device);
        $this->presence->present = [];
        $this->store->decide($this->yves, $approved, 'approved');
        $this->assertSame('claimed', $this->store->outcome($approved)['status'], 'only a refusal is ended for the computer');
    }

    /**
     * A change the computer may have run without an approval shows on the card too: refusing it while the computer
     * is offline proves nothing, so it still waits for the computer or the cron.
     */
    public function testARefusalOfAChangeThatMayHaveRunUnapprovedStillWaits(): void
    {
        $device = $this->link();
        $this->store->hello($device, 'PC', '0.6.0', [['path' => 'C:\\Devis', 'label' => 'Devis']], [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $device = $this->store->deviceOf($this->yves, Uuid::fromBytes($device['id'])->toString());
        $ruled = $this->parkedWrite($this->store, $device);
        $this->stale($device);
        $this->store->decide($this->yves, $ruled, 'refused');
        $this->assertSame('claimed', $this->store->outcome($ruled)['status'], 'the computer keeps a folder rule');

        $fresh = $this->link();
        $first = $this->parkedWrite($this->store, $fresh);
        $this->store->decide($this->yves, $first, 'always_folder');
        $second = $this->parkedWrite($this->store, $fresh, 'm-2');
        $this->stale($fresh);
        $this->store->decide($this->yves, $second, 'refused');
        $this->assertSame('claimed', $this->store->outcome($second)['status'], 'a rule given in Portia since its last hello');

        $other = $this->link();
        $conversation = Uuid::uuid4()->toString();
        $granted = $this->store->enqueue($other, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir'], $conversation, 'm-1', 'call-1');
        $this->store->claimNext($other);
        $this->store->decide($this->yves, $granted, 'conversation_hour');
        $this->store->finish($other, $granted, 'done', [], null);
        // Asked long ago, taken late: the hour runs from the answer, which comes after the computer took it (review).
        $this->age($granted, 3800, 3650);
        $again = $this->store->enqueue($other, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir'], $conversation, 'm-2', 'call-2');
        $elsewhere = $this->store->enqueue($other, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir'], Uuid::uuid4()->toString(), 'm-3', 'call-3');
        $this->store->claimNext($other);
        $this->store->claimNext($other);
        $this->stale($other);
        $this->store->decide($this->yves, $again, 'refused');
        $this->store->decide($this->yves, $elsewhere, 'refused');
        $this->assertSame('claimed', $this->store->outcome($again)['status'], 'its conversation was given an hour');
        $this->assertSame('refused', $this->store->outcome($elsewhere)['status'], 'another conversation was not');
    }

    public function testAComputerBusyWithAnOlderActionIsBusyNotGone(): void
    {
        $device = $this->link();
        $command = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'run_command', ['command' => 'dir']);
        $this->store->claimNext($device);
        $read = $this->store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'read_file', ['path' => 'C:\\a.txt']);

        $this->assertTrue($this->store->busyWithAnother($device, $read));
        $this->assertFalse($this->store->busyWithAnother($device, $command), 'not busy with itself');
        $this->assertFalse($this->store->busyWithAnother($this->link(), $read), 'another computer is not busy with it');
        $this->store->finish($device, $command, 'done', [], null);
        $this->assertFalse($this->store->busyWithAnother($device, $read));
    }

    /** A write the Chat's message `$message` is parked on, taken by the computer; returns its id. */
    private function parkedWrite(CompanionStore $store, array $device, string $message = 'm-1'): string
    {
        $conversation = Uuid::uuid4()->toString();
        $id = $store->enqueue($device, $this->workspace, $this->yves, 'Chat', 'write_file', ['path' => 'C:\\a.txt'], $conversation, $message, 'call-1');
        $store->claimNext($device);

        return $id;
    }

    /** Moves an action back in time: asked $created seconds ago, taken $claimed seconds ago. */
    private function age(string $id, int $created, ?int $claimed = null): void
    {
        $at = fn (int $seconds): string => (new \DateTimeImmutable())->modify('-' . $seconds . ' seconds')->format('Y-m-d H:i:s');
        $this->db->executeStatement(
            'UPDATE companion_action SET created_at = ?, claimed_at = ? WHERE id = ?',
            [$at($created), $claimed === null ? null : $at($claimed), Uuid::fromString($id)->getBytes()],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY]
        );
    }

    /** A write the computer took and that now waits for an answer in Portia; returns its id. */
    private function waitingWrite(array $device): string
    {
        $id = $this->store->enqueue(
            $device,
            $this->workspace,
            $this->yves,
            'Chat',
            'write_file',
            ['path' => 'C:\\a.txt'],
        );
        $this->store->claimNext($device);

        return $id;
    }

    private function stale(array $device): void
    {
        $this->db->executeStatement(
            "UPDATE companion_device SET last_seen_at = '2020-01-01 00:00:00' WHERE id = ?",
            [$device['id']],
            [ParameterType::BINARY]
        );
    }

    /** A project with two folders of this computer filed in it; returns the project's id. */
    private function project(array $device): string
    {
        $this->store->hello($device, 'PC', '0.6.0', [['path' => 'C:\\Devis', 'label' => 'Devis']]);
        $project = Uuid::uuid4();
        $this->db->insert('work_folder', ['id' => $project->getBytes(), 'name' => 'Clients'], ['id' => ParameterType::BINARY]);
        $id = Uuid::fromBytes($device['id'])->toString();
        $this->assertIsArray($this->store->fileInProject($this->yves, $project->toString(), $id, 'C:\\Devis'));
        $this->assertIsArray($this->store->fileInProject($this->yves, $project->toString(), $id, 'C:\\Devis\\2026'));
        $this->presence->asked = [];

        return $project->toString();
    }

    public function testMyComputersShowsEachVersionAgainstTheNewestOneHandedOut(): void
    {
        $old = $this->link();
        $this->store->hello($old, 'PC-ANCIEN', '0.5.0', []);
        $current = $this->link();
        $this->store->hello($current, 'PC-RECENT', '0.5.1', []);
        $private = sys_get_temp_dir() . '/companion-devices-' . bin2hex(random_bytes(6));
        $handler = new CompanionAccountRequestHandler($this->store, new CompanionReleases($private));
        $request = (new ServerRequest([], [], 'https://portia.test/api/companion/devices', 'GET'))->withAttribute(UserEntity::class, $this->yves);

        $before = json_decode((string) $handler->handle($request)->getBody(), true);
        mkdir($private . '/companion/windows', 0777, true);
        file_put_contents($private . '/companion/windows/Portia_0.5.1_x64-setup.exe', 'installer');
        file_put_contents($private . '/companion/windows/Portia_0.5.1_x64-setup.exe.sig', 'signature');
        $after = json_decode((string) $handler->handle($request)->getBody(), true);
        array_map('unlink', glob($private . '/companion/windows/*'));
        rmdir($private . '/companion/windows');
        rmdir($private . '/companion');
        rmdir($private);

        $this->assertFalse($before['download'], 'nothing to download before a release');
        $this->assertEquals(['PC-RECENT' => true, 'PC-ANCIEN' => true], array_column($before['data'], 'up_to_date', 'name'));
        $this->assertTrue($after['download']);
        $this->assertEquals(['PC-RECENT' => true, 'PC-ANCIEN' => false], array_column($after['data'], 'up_to_date', 'name'));
        $this->assertEquals(['PC-RECENT' => '0.5.1', 'PC-ANCIEN' => '0.5.0'], array_column($after['data'], 'version', 'name'));
    }

    private function link(): array
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.1.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);

        return $this->store->deviceByToken($this->store->claimPairing($pairing['id'], $pairing['secret'])['token']);
    }
}
