<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft\TreeImport;

use InvalidArgumentException;
use Microsoft\Application\TreeImport\SharePointFolder;
use Microsoft\Application\TreeImport\TreeChoice;
use Microsoft\Application\TreeImport\TreeChoiceReader;
use PHPUnit\Framework\TestCase;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** AX Brain et SharePoint, lot 3 : le choix fait à l'écran, lu depuis la requête. */
final class TreeChoiceTest extends TestCase
{
    public function testTheLastRuleHoldsBelowTheLastLevel(): void
    {
        $choice = (new TreeChoiceReader())->read(['levels' => ['team', 'Client']]);
        $folder = new SharePointFolder('x', 'Deep', '/a/b/c/Deep');

        self::assertSame(WorkFolderType::TEAM, $choice->typeOf($folder, 1));
        self::assertSame(WorkFolderType::CLIENT, $choice->typeOf($folder, 2));
        self::assertSame(WorkFolderType::CLIENT, $choice->typeOf($folder, 5));
    }

    public function testAnExceptionWinsAndABranchCanBeIgnored(): void
    {
        $choice = (new TreeChoiceReader())->read([
            'levels' => ['team', 'client', 'project'],
            'overrides' => ['item-a' => 'project', 'item-b' => 'ignore'],
        ]);

        self::assertSame(WorkFolderType::PROJECT, $choice->typeOf(new SharePointFolder('item-a', 'A', '/A'), 1));
        self::assertTrue($choice->isIgnored(new SharePointFolder('item-b', 'B', '/B')));
        self::assertFalse($choice->isIgnored(new SharePointFolder('item-a', 'A', '/A')));
    }

    public function testARuleThatIsNotATypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TreeChoiceReader())->read(['levels' => ['team', 'department']]);
    }

    public function testAnEmptyChoiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TreeChoiceReader())->read([]);
    }

    public function testAnExceptionThatIsNeitherATypeNorIgnoreIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TreeChoiceReader())->read(['levels' => ['team'], 'overrides' => ['item' => 'skip']]);
    }
}
