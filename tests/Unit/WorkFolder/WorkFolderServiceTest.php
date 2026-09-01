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
    public function testProjectCanBeAttachedToClientFolder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $client = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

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

    public function testClientCannotHaveParent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $parent = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);

        (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::CLIENT,
            'Nested client',
            $user,
            parent: $parent
        );
    }

    public function testProjectCannotBeAttachedToProjectInV1(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Internal launch', $user);

        $repo = $this->createMock(WorkFolderRepositoryInterface::class);
        $repo->expects(self::never())->method('add');

        $this->expectException(InvalidArgumentException::class);

        (new WorkFolderService($repo))->create(
            $workspace,
            WorkFolderType::PROJECT,
            'Nested phase',
            $user,
            parent: $project
        );
    }

}
