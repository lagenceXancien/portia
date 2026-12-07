<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionTools;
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
        self::assertSame([], (new PortiaApi($this->createMock(ContainerInterface::class), dirname(__DIR__, 3)))->find('api keys'));
    }
}
