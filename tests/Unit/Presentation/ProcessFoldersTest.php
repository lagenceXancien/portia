<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Application\Services\ResourceMoveService;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use ArrayIterator;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessFolders;
use RuntimeException;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** 08/11: the « Folder » block makes the subfolders not there yet, and stops on a team that does not exist. */
final class ProcessFoldersTest extends TestCase
{
    public function testItMakesOnlyTheMissingSubfoldersAndStopsOnAnUnknownTeam(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Client', $owner);
        $brief = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brief', $owner);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        foreach (['filterByParent', 'filterNotTrashed', 'filterByWorkspace', 'filterByType', 'search'] as $filter) {
            $folders->method($filter)->willReturnSelf();
        }
        $folders->method('getIterator')->willReturnCallback(static fn () => new ArrayIterator([$brief]));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory());
        $service = $this->createMock(WorkFolderService::class);
        $made = [];
        $service->method('create')->willReturnCallback(
            static function ($space, WorkFolderType $type, string $name) use (&$made, $workspace, $owner) {
                $made[] = [$type, $name];

                return new WorkFolderEntity($workspace, $type, $name, $owner);
            },
        );
        $moves = (new \ReflectionClass(ResourceMoveService::class))->newInstanceWithoutConstructor();
        $work = new ProcessFolders($service, $folders, $access, $moves);

        $kept = $work->apply(['subfolders' => ['brief', 'Budget'], 'team' => ''], $client, $owner);
        self::assertSame(['Budget'], $kept['made']);
        self::assertSame([[WorkFolderType::PROJECT, 'Budget']], $made);

        // 08/12: « nom : {Nom du prospect} » opens the prospect's folder, its subfolders made in it.
        $made = [];
        $opened = $work->apply(['name' => 'Dupain', 'subfolders' => ['Devis'], 'team' => ''], $client, $owner);
        self::assertSame([[WorkFolderType::PROJECT, 'Dupain'], [WorkFolderType::PROJECT, 'Devis']], $made);
        self::assertArrayHasKey('folder_id', $opened);
        // The same name again: the folder there is used, nothing is made.
        $made = [];
        $again = $work->apply(['name' => 'brief', 'subfolders' => [], 'team' => ''], $client, $owner);
        self::assertSame([], $made);
        self::assertSame((string) $brief->getId(), $again['folder_id']);
        // An answer not given leaves the run where it is.
        self::assertArrayNotHasKey('folder_id', $work->apply(['name' => '{Nom}', 'subfolders' => [], 'team' => ''], $client, $owner));

        $this->expectExceptionObject(new RuntimeException('team_missing'));
        $work->apply(['subfolders' => [], 'team' => 'Ventes'], $client, $owner);
    }
}
