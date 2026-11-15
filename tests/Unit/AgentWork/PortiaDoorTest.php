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
        self::assertNull(MissionTools::domainOf('/api/workspaces'));
        // A prefix is a whole segment: « /api/libraryX » is not the library.
        self::assertNull(MissionTools::domainOf('/api/libraryX'));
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
