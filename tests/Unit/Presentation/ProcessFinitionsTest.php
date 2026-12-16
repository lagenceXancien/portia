<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Application\Services\ResourceMoveService;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use ArrayIterator;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessFolders;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * Fix #7 finitions:
 * - 7a: Folder step can bear a name (in `nom :` or as a placeholder label), creates its subfolders INSIDE that folder,
 *   fills `{answer}` placeholders in subfolders too, and returns `folder_name`.
 * - 7c: Chat instructions never tell the model to say it cannot create a project when delegating to an Agent.
 */
final class ProcessFinitionsTest extends TestCase
{
    public function testFolderStepCanBearANameAndCreatesSubfoldersInsideThatNamedFolder(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $root = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospection', $owner);

        // 1. A folder tag `[Dossier : {Nom du prospect} ; sous-dossiers : Brief {Nom du prospect}, Reco]` carries the name.
        $read = ProcessTags::read("[Processus : Prospect ; au lancement, demander : Nom du prospect]\n[Dossier : {Nom du prospect} ; sous-dossiers : Brief {Nom du prospect}, Reco]\n[Fin]");
        $folderStep = $read['segments'][0]['step'];
        self::assertSame('{Nom du prospect}', $folderStep['name'] ?? null);

        $node = [
            'id' => 'f1',
            'type' => 'folder',
            'label' => '{Nom du prospect}',
            'config' => ['name' => '{Nom du prospect}', 'subfolders' => ['Brief {Nom du prospect}', 'Reco'], 'team' => ''],
        ];
        $filled = ProcessSteps::filled($node, [['label' => 'Nom du prospect', 'type' => 'text', 'value' => 'Maison Kora']]);
        self::assertSame('Maison Kora', $filled['config']['name']);
        self::assertSame(['Brief Maison Kora', 'Reco'], $filled['config']['subfolders']);

        // 2. ProcessFolders::apply creates the named folder inside $root, and creates ALL subfolders INSIDE that opened folder!
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        foreach (['filterByParent', 'filterNotTrashed', 'filterByWorkspace', 'filterByType', 'search'] as $filter) {
            $folders->method($filter)->willReturnSelf();
        }
        $folders->method('getIterator')->willReturnCallback(static fn () => new ArrayIterator([]));

        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory());

        $created = [];
        $service = $this->createMock(WorkFolderService::class);
        $service->method('create')->willReturnCallback(
            static function ($space, WorkFolderType $type, string $name, $creator = null, $summary = null, $status = null, ?WorkFolderEntity $parent = null) use (&$created, $workspace, $owner) {
                $entity = (new WorkFolderEntity($workspace, $type, $name, $owner))->setParent($parent);
                $created[] = ['name' => $name, 'parent' => $parent?->getName(), 'entity' => $entity];

                return $entity;
            },
        );
        $moves = (new \ReflectionClass(ResourceMoveService::class))->newInstanceWithoutConstructor();
        $work = new ProcessFolders($service, $folders, $access, $moves);

        $kept = $work->apply($filled['config'], $root, $owner);

        self::assertSame('Maison Kora', $kept['folder_name'] ?? null);
        self::assertSame((string) $created[0]['entity']->getId(), $kept['folder_id'] ?? null);
        self::assertSame('Prospection', $created[0]['parent']);
        self::assertSame('Brief Maison Kora', $created[1]['name']);
        self::assertSame('Maison Kora', $created[1]['parent'], 'Subfolder 1 must be created inside the named folder, not root');
        self::assertSame('Reco', $created[2]['name']);
        self::assertSame('Maison Kora', $created[2]['parent'], 'Subfolder 2 must be created inside the named folder, not root');
    }

    public function testChatLimitsTellModelNotToSayItCannotCreateProjectWhenDelegatingToAnAgent(): void
    {
        self::assertStringContainsString('call_agent', ToolCollection::LIMITS);
        self::assertStringContainsString('never say you cannot', strtolower(ToolCollection::LIMITS));
    }
}
