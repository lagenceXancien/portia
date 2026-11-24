<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderServiceTest extends TestCase
{
    public function testProjectCanBeAttachedToAProject(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === $client
                    && $folder->getName() === 'Website rebuild'
            ))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');

        $folder = (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::PROJECT,
            'Website rebuild',
            $user,
            'Landing page and content refresh.',
            parent: $client
        );

        self::assertSame($client, $folder->getParent());
        self::assertSame('Landing page and content refresh.', $folder->getSummary());
    }

    public function testProjectCanBeCreatedWithoutParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(
                fn(WorkFolderEntity $folder): bool =>
                    $folder->getType() === WorkFolderType::PROJECT
                    && $folder->getParent() === null
                    && $folder->getName() === 'Internal launch'
            ))
            ->willReturnSelf();
        $repo->expects(self::once())->method('flush');

        $folder = (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::PROJECT,
            'Internal launch',
            $user
        );

        self::assertNull($folder->getParent());
    }

    public function testAProjectSitsInATeamAndItsFoldersKeepTheirProject(): void
    {
        // Trou n°7 : espace → équipe → projet → dossiers.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->method('add')->willReturnSelf();
        $service = new WorkFolderService($repo);

        $unit = $service->create($workspace, WorkFolderType::TEAM, 'Équipe Nord', $user);
        $client = $service->create($workspace, WorkFolderType::PROJECT, 'Acme', $user, parent: $unit);
        $shoot = $service->create($workspace, WorkFolderType::PROJECT, 'Shoot', $user, parent: $client);

        self::assertSame([$unit, $client], $shoot->getAncestors());
        self::assertSame($client, $shoot->getRootProject());
        self::assertNull($unit->getRootProject());
    }

    /** @dataProvider misplacedFolders */
    public function testATeamStaysAtTheTop(
        WorkFolderType $type,
        WorkFolderType $parentType,
    ): void {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $parent = new WorkFolderEntity($workspace, $parentType, 'Parent', $user);
        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);
        (new WorkFolderService($repo))->create($workspace, $type, 'Misplaced', $user, parent: $parent);
    }

    /** @return iterable<string,array{WorkFolderType,WorkFolderType}> */
    public static function misplacedFolders(): iterable
    {
        yield 'team in a team' => [WorkFolderType::TEAM, WorkFolderType::TEAM];
        yield 'team in a project' => [WorkFolderType::TEAM, WorkFolderType::PROJECT];
    }

    public function testSubfoldersNestWithoutLimitAndKeepTheirProject(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->method('add')->willReturnSelf();
        $service = new WorkFolderService($repo);

        $folder = $client;
        $path = [];
        foreach (['Campaign', 'Shoot', 'Rushes', 'Day 1', 'Camera A'] as $name) {
            $path[] = $folder;
            $folder = $service->create($workspace, WorkFolderType::PROJECT, $name, $user, parent: $folder);
        }

        self::assertSame($path, $folder->getAncestors());
        self::assertSame($client, $folder->getRootProject());
        self::assertSame($client, $client->getRootProject());
        self::assertSame([], $client->getAncestors());
    }

    public function testFolderInAnotherWorkspaceCannotBeTheParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [, $otherWorkspace] = Fixtures::userAndWorkspace();
        $foreign = new WorkFolderEntity($otherWorkspace, WorkFolderType::PROJECT, 'Elsewhere', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);

        (new WorkFolderService($repo))->create($workspace, WorkFolderType::PROJECT, 'Nested', $user, parent: $foreign);
    }

    /** Lot 1 of « Projets » (18/11): a project at the top is a Projet, and what is under it are its folders. */
    public function testAProjectAtTheTopIsAProjetAndItsFoldersAreNot(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $top = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Internal launch', $user);
        $child = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Drafts', $user))->setParent($top);

        self::assertSame($top, $child->getRootProject());
        self::assertTrue($top->isProjet());
        self::assertFalse($child->isProjet());
        self::assertSame([$top], $child->getAncestors());
    }

}
