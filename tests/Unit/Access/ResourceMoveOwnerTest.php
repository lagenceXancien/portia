<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\ResourceMoveService;
use PHPUnit\Framework\TestCase;

/**
 * Lot 7 of « Projets » (18/11): filing one's creation in one's project said « 1 personne gagne l'accès », the person
 * being the one filing. The resource's owner owns it wherever it sits: a move neither gives nor takes it from them.
 */
final class ResourceMoveOwnerTest extends TestCase
{
    public function testTheOwnerOfWhatMovesNeitherGainsNorLosesIt(): void
    {
        $moves = (new \ReflectionClass(ResourceMoveService::class))->newInstanceWithoutConstructor();
        $diff = new \ReflectionMethod($moves, 'diff');
        $person = fn (string $id, string $role): array => ['principal_type' => 'USER', 'principal_id' => $id, 'role' => $role];
        $next = ['user:me' => $person('me', 'MANAGER'), 'user:awa' => $person('awa', 'EDITOR')];

        [$gained, $lost] = $diff->invoke($moves, [], $next, 'user:me');

        self::assertSame([$person('awa', 'EDITOR')], $gained);
        self::assertSame([], $lost);
        // Without an owner, everyone the folder brings is said.
        self::assertCount(2, $diff->invoke($moves, [], $next)[0]);
    }
}
