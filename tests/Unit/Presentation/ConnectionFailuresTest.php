<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Connectors\ConnectionFailures;

final class ConnectionFailuresTest extends TestCase
{
    /** What the server or the network said never reaches the user: one plain, translatable sentence does. */
    public function testAFailedSyncIsToldInOnePlainSentence(): void
    {
        $handler = new class {
            use ConnectionFailures;

            public function run(\Throwable $th, ConnectorEntity $connector): never
            {
                $this->refuse($th, $connector);
            }
        };

        try {
            $handler->run(
                new SyncFailedException('The server failed while being contacted (HTTP 503).'),
                $this->createMock(ConnectorEntity::class),
            );
        } catch (HttpException $e) {
            $this->assertSame('This connector did not answer. Try again in a moment.', $e->getMessage());
            $this->assertInstanceOf(SyncFailedException::class, $e->getPrevious());
            return;
        }
    }
}
