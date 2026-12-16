<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionAccess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/** Folders of the same name are told apart by where they sit. */
final class MissionAccessFolderPathTest extends TestCase
{
    public function testAFolderIsNamedWithItsParents(): void
    {
        $client = $this->createConfiguredMock(WorkFolderEntity::class, ['getName' => 'Client', 'getParent' => null]);
        $brief = $this->createConfiguredMock(WorkFolderEntity::class, ['getName' => 'Brief', 'getParent' => $client]);

        $path = new ReflectionMethod(MissionAccess::class, 'path');
        self::assertSame('Client / Brief', $path->invoke(null, $brief));
        self::assertSame('Client', $path->invoke(null, $client));
    }
}
