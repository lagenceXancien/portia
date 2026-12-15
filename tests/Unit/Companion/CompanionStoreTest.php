<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionReleases;
use Companion\Infrastructure\CompanionStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Laminas\Diactoros\ServerRequest;
use Migrations\Sqlite\Version46950;
use Migrations\Sqlite\Version46970;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionAccountRequestHandler;
use Psr\Log\NullLogger;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/** Portia on the person's computer: linking, the token, and the queue the Chat and the computer share. */
final class CompanionStoreTest extends TestCase
{
    private Connection $db;
    private CompanionStore $store;
    private UserEntity $yves;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE user (id BLOB PRIMARY KEY, first_name VARCHAR(80), last_name VARCHAR(80), email VARCHAR(255), status SMALLINT)');
        $this->db->executeStatement('CREATE TABLE workspace (id BLOB PRIMARY KEY)');
        require_once dirname(__DIR__, 3) . "/migrations/sqlite/Version46950.php";
        $migration = new Version46950($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement());
        }
        $this->db->executeStatement('CREATE TABLE work_folder (id BLOB PRIMARY KEY, name VARCHAR(255))');
        require_once dirname(__DIR__, 3) . "/migrations/sqlite/Version46980.php";
        $projects = new \Migrations\Sqlite\Version46980($this->db, new NullLogger());
        $projects->up(new Schema());
        foreach ($projects->getSql() as $query) {
            $this->db->executeStatement($query->getStatement());
        }
        require_once dirname(__DIR__, 3) . "/migrations/sqlite/Version46970.php";
        $columns = new Version46970($this->db, new NullLogger());
        $columns->up($this->db->createSchemaManager()->introspectSchema());
        foreach ($columns->getSql() as $query) {
            $this->db->executeStatement($query->getStatement());
        }

        $this->yves = new UserEntity(new Email('yves@example.test'), new FirstName('Yves'), new LastName('Sieni'));
        $this->workspace = new WorkspaceEntity($this->yves, new Name('Agence'));
        $this->db->insert('user', ['id' => $this->yves->getId()->getValue()->getBytes(), 'first_name' => 'Yves', 'last_name' => 'Sieni', 'email' => 'yves@example.test', 'status' => 1], ['id' => ParameterType::BINARY]);
        $this->db->insert('workspace', ['id' => $this->workspace->getId()->getValue()->getBytes()], ['id' => ParameterType::BINARY]);
        $this->store = new CompanionStore($this->db);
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
