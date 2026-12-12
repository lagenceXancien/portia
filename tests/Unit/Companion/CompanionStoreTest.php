<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Tests\Support\CompanionDatabase;
use Tests\Support\FakePresence;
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
        $this->assertSame(['status' => 'done', 'output' => ['entries' => [['name' => 'devis.txt']]], 'error' => null], $this->store->outcome($id));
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
            [['ring', 'device:' . Uuid::fromBytes($device['id'])->toString(), 'jobs', 'always_folder']],
            $signal->calls,
            'its own computer, once, and the answer is already there to be read'
        );
        $this->assertFalse($store->decide($this->yves, $write, 'refused'));
        $this->assertCount(1, $signal->calls, 'an answer already given rings nobody');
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
        $this->assertCount(3, $this->signal->calls, 'the computer is still rung');
        $this->store->claimNext($device);
        $this->assertTrue($this->store->decide($this->yves, $command, 'approved'));
        $this->db->commit();

        $this->assertSame([$warning, $warning], $this->logger->records);
        $this->assertCount(4, $this->signal->calls);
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

    private function link(): array
    {
        $pairing = $this->store->createPairing('PC', 'windows', '0.1.0');
        $this->store->decidePairing($pairing['code'], $this->yves, true);

        return $this->store->deviceByToken($this->store->claimPairing($pairing['id'], $pairing['secret'])['token']);
    }
}
