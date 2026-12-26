<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionTools;
use AgentWork\Application\OperationGateway;
use AgentWork\Application\PortiaAccess;
use AgentWork\Application\PortiaAnswer;
use PHPUnit\Framework\TestCase;
use Presentation\Services\PortiaApi;
use Psr\Container\ContainerInterface;

/** La porte Portia, lot 1 (15/11): what an Agent may find and read, and under which part of its sheet. */
final class PortiaDoorTest extends TestCase
{
    public function testTheDoorStaysOutOfSignInKeysBillingAndItself(): void
    {
        self::assertTrue(PortiaApi::allowed('/api/work-folders/01a1dab4-9467-71ed-b04c-38060c0eeda8/tasks'));
        foreach (['/api/auth/login', '/api/account/api-keys', '/api/billing/plans', '/api/mcp/studios', '/api/agent-work/mcp/x',
            '/api/library/memories', '/api/library/memories/quota',
            '/admin/api/users', '/api/work-folders/../account', 'work-folders'] as $path) {
            self::assertFalse(PortiaApi::allowed($path), $path);
        }
    }

    public function testEachAddressFallsUnderOnePartOfTheSheet(): void
    {
        self::assertSame('folders', MissionTools::domainOf('/api/work-folders/abc/items'));
        self::assertSame('folders', MissionTools::domainOf('/api/work-folder-tasks'));
        self::assertSame('documents', MissionTools::domainOf('/api/editor/documents/abc'));
        self::assertSame('library', MissionTools::domainOf('/api/library/conversations'));
        self::assertSame('documents', MissionTools::domainOf('/api/library/documents/abc'));
        self::assertNull(MissionTools::domainOf('/api/workspaces'));
        // A prefix is a whole segment: « /api/libraryX » is not the library.
        self::assertNull(MissionTools::domainOf('/api/libraryX'));
    }

    public function testWhatAChangeIsFollowsYvesRules(): void
    {
        // The rest follows the work's mode.
        self::assertSame('normal', MissionTools::writeRule('POST', '/api/work-folders/abc/items'));
        self::assertSame('normal', MissionTools::writeRule('PATCH', '/api/work-folder-tasks/abc'));
        // Always asked: delete, share, move, publish, send, trash.
        foreach ([['DELETE', '/api/work-folders/abc/items/def'], ['POST', '/api/presentations/abc/send'], ['POST', '/api/presentations/abc/publish'],
            ['POST', '/api/access/library_item/abc/trash'], ['PUT', '/api/access/library_item/abc/members/u1'], ['POST', '/api/visual-studio/projects/abc/share']] as [$method, $path]) {
            self::assertSame('sensitive', MissionTools::writeRule($method, $path), $method . ' ' . $path);
        }
        // Never, even approved: workspaces and members, the Agents and their rights, connectors, public pages, purges, reads.
        foreach ([['DELETE', '/api/workspaces/abc'], ['POST', '/api/workspaces/abc/invitations'], ['POST', '/api/missions/agent-access'],
            ['POST', '/api/connectors/x'], ['POST', '/api/public/presentations/t/review'], ['DELETE', '/api/access/library_item/abc/permanent'],
            ['GET', '/api/work-folders'], ['POST', '/api/billing/checkout'], ['POST', '/admin/api/users']] as [$method, $path]) {
            self::assertSame('closed', MissionTools::writeRule($method, $path), $method . ' ' . $path);
        }
    }

    public function testAChangeSaysWhichFieldsItExpects(): void
    {
        $api = new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3));
        $note = array_values(array_filter($api->find('folder items', ['post']), static fn (array $found): bool => $found['what'] === 'Create Work Folder Item'))[0] ?? null;
        self::assertNotNull($note);
        // The 15/11 trial sent « content »: the inventory now says « body », and that type and title are required.
        self::assertSame('string', $note['fields']['body']);
        self::assertStringContainsString('required', $note['fields']['title']);
        self::assertStringContainsString('in:note,artifact', $note['fields']['type']);
        // A read carries no fields.
        self::assertArrayNotHasKey('fields', $api->find('folder items')[0]);
        // The 07/12 trial: a Routine's Agent guessed how to fill a process at launch; the inventory now says it.
        $launch = array_values(array_filter($api->find('launch folder process', ['post'])))[0] ?? null;
        self::assertStringContainsString('required', $launch['fields']['process_id'] ?? '');
        self::assertStringContainsString('"ask" list', $launch['fields']['answers'] ?? '');
    }

    public function testTheApprovalCardNamesTheOperation(): void
    {
        $api = new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3));
        self::assertSame('Create Work Folder Item', $api->describe('POST', '/api/work-folders/01a1dab4-9467-71ed-b04c-38060c0eeda8/items'));
        self::assertNull($api->describe('POST', '/api/nowhere'));
    }

    public function testFindReadsTheInventoryAndLeavesTheClosedAddressesOut(): void
    {
        $found = (new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3)))->find('folder tasks');
        self::assertNotSame([], $found);
        foreach ($found as $one) {
            self::assertSame('GET', $one['method']);
            self::assertStringContainsString('folder', strtolower($one['path'] . $one['what']));
            self::assertTrue(PortiaApi::allowed(preg_replace('/\{[^}]+\}/', 'x', $one['path'])), $one['path']);
        }
        self::assertNotContains('/api/account/api-keys', array_column((new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3)))->find('api keys'), 'path'));
    }

    /** 24/12, with the real Agent: « notes » found nothing, and one word too many found nothing either. */
    public function testFindUnderstandsPortiasOwnWordsAndGivesTheNearest(): void
    {
        $api = new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3));
        $paths = static fn (string $query): array => array_column($api->find($query, ['get', 'post']), 'path');

        self::assertContains('/api/work-folders/{folder_id}/items', $paths('notes'));
        self::assertSame('/api/work-folders', $paths('work folders')[0], 'the thing itself before what hangs from it');
        self::assertSame($paths('task'), $paths('tasks'));
        $nearest = $paths('create a task in a zebra');
        self::assertContains('/api/work-folders/{folder_id}/tasks', $nearest);
        self::assertLessThanOrEqual(20, count($nearest));
        self::assertSame([], $paths('zebra'));
        self::assertSame(1, array_count_values($paths('update work folder task'))['/api/work-folder-tasks/{id}'] ?? 0);
    }

    /** 24/12, measured in the real trials: half the price of a small request was the wrapping of what the Agent read. */
    public function testTheAgentReadsWhatPortiaSaysWithoutWhatIsOnlyForItsPages(): void
    {
        $task = ['object' => 'work_folder_task', 'title' => 'Appeler Marc', 'due_at' => 1799949600, 'remind_at' => null,
            'user' => ['id' => 'u1', 'first_name' => 'Awa', 'last_name' => 'Diop', 'name' => 'Awa Diop', 'avatar' => 'https://…'],
            'access' => ['effective_role' => 'EDITOR', 'capabilities' => ['read' => true]], 'metadata' => (object) []];
        $read = static fn (mixed $data, bool $whole): string => PortiaAnswer::read(
            json_encode($data),
            new PortiaAccess(),
            'Africa/Abidjan',
            $whole,
        );

        self::assertSame('{"object":"work_folder_task","title":"Appeler Marc","due_at":"2027-01-14T18:00+00:00",'
            . '"remind_at":null,"user":{"id":"u1","name":"Awa Diop"},"access":{"effective_role":"EDITOR"},"metadata":{}}',
            $read($task, false));

        // A long list gives the beginning of its long texts; one document, or whoever asks for it, the whole.
        $long = str_repeat('Un paragraphe. ', 500);
        $list = ['object' => 'list', 'data' => [['id' => 'a', 'body' => $long], ['id' => 'b', 'body' => $long]]];
        self::assertStringContainsString('… [7500 caractères en tout]', $read($list, false));
        self::assertLessThan(700, strlen($read($list, false)));
        self::assertStringNotContainsString('caractères en tout', $read($list, true));
        self::assertStringNotContainsString('caractères en tout', $read(['object' => 'document', 'content' => $long . $long], false));

        // An answer too long for one reading is read page after page, nothing lost between two.
        $words = implode(' ', range(1, 30000));
        $page = static fn (int $number): string => PortiaAnswer::read(
            json_encode(['content' => $words]),
            new PortiaAccess(),
            'UTC',
            false,
            $number,
        );
        self::assertStringEndsWith('[page 1 sur 3 : la suite avec page=2, ou resserre la demande avec query]', $page(1));
        self::assertStringEndsWith('[page 3 sur 3]', $page(3));
        $whole = implode('', array_map(static fn (int $number): string =>
            substr($page($number), 0, strrpos($page($number), "\n[page")), [1, 2, 3]));
        self::assertSame($words, json_decode($whole, true)['content']);

        // A document gives its text, not the same text again in the editor's blocks (25/12).
        $page = ['content' => 'Bonjour.', 'editor' => ['value' => ['blocks' => [['id' => 'a']]], 'version' => 3]];
        self::assertSame('{"object":"editor_document","content":"Bonjour."}', $read(['object' => 'editor_document'] + $page, true));

        // The answer to a change does not repeat the text the Agent has just written.
        self::assertStringContainsString(
            '{"status":201,"ok":true,"answer":{"id":"n1","body":"Un paragraphe.',
            $told = OperationGateway::told(MissionTools::WRITE, ['status' => 'done', 'result' => [
                'output' => json_encode(['status' => 201, 'ok' => true, 'answer' => ['id' => 'n1', 'body' => $long]]),
            ]]),
        );
        self::assertLessThan(400, strlen($told));
    }

    public function testASearchGivesOneLineAnAddressWithWhatItExpects(): void
    {
        $api = new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3));
        $lines = explode("\n", PortiaAnswer::addresses($api->find('work folder task', ['get', 'post', 'patch'], 60)));

        self::assertContains('GET /api/work-folders/{folder_id}/tasks · List Work Folder Tasks', $lines);
        $create = array_values(preg_grep('#^POST /api/work-folders/\{folder_id\}/tasks ·#', $lines));
        self::assertStringContainsString('title* max:255; description; status in:todo,', $create[0]);
        self::assertStringContainsString('Rien ne correspond', PortiaAnswer::addresses([]));

        // A document is corrected by its passages: what only the editor's page sends is not offered.
        $lines = explode("\n", PortiaAnswer::addresses($api->find('editor document', ['patch'], 60)));
        $correct = array_values(preg_grep('#^PATCH /api/editor/documents/\{id\} ·#', $lines));
        self::assertStringEndsWith(
            ' · title max:255; content; edits array; edits.*.old_string*; edits.*.new_string',
            $correct[0] ?? '',
        );
    }
}
