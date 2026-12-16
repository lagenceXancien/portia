<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\NotFoundException;
use Presentation\Services\ProjectFiling;
use Presentation\Validation\ValidationException;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Lot 2 of « Projets »: one way to put a creation in a project, its folder and its link together. */
final class ProjectFilingTest extends TestCase
{
    public function testAStudioRequestNamesItsProjectOrNone(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $user);
        $filing = $this->filing((new InMemoryWorkFolderRepository())->add($project));

        self::assertNull($filing->folder($this->request($workspace, $user, [])));
        self::assertNull($filing->folder($this->request($workspace, $user, ['work_folder_id' => ''])));
        self::assertSame($project, $filing->folder($this->request($workspace, $user, ['work_folder_id' => (string) $project->getId()])));
    }

    public function testAMalformedOrForeignProjectIsRefusedBeforeAnythingIsMade(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$other, $elsewhere] = Fixtures::userAndWorkspace();
        $foreign = new WorkFolderEntity($elsewhere, WorkFolderType::PROJECT, 'Theirs', $other);
        $filing = $this->filing((new InMemoryWorkFolderRepository())->add($foreign));

        try {
            $filing->folder($this->request($workspace, $user, ['work_folder_id' => 'nope']));
            self::fail('A malformed id was accepted.');
        } catch (ValidationException) {
        }

        $this->expectException(NotFoundException::class);
        $filing->folder($this->request($workspace, $user, ['work_folder_id' => (string) $foreign->getId()]));
    }

    public function testACreationIsFiledWithItsLink(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $user);
        $image = Fixtures::image($workspace, $user, 'Poster');
        $persisted = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $em->expects(self::once())->method('flush');

        (new ProjectFiling(new InMemoryWorkFolderRepository(), new InMemoryWorkFolderLinkRepository(), $em))
            ->file($project, $image, $user);

        self::assertSame($project, $image->getWorkFolder());
        self::assertCount(1, $persisted);
        self::assertInstanceOf(WorkFolderLinkEntity::class, $persisted[0]);
        self::assertSame($project, $persisted[0]->getFolder());
        self::assertTrue($persisted[0]->getResourceId()->equals($image->getId()));
    }

    public function testAMovedItemTakesItsLinkAlong(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $from = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Before', $user);
        $to = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'After', $user);
        $image = Fixtures::image($workspace, $user, 'Poster');
        $links = (new InMemoryWorkFolderLinkRepository())
            ->add(new WorkFolderLinkEntity($from, WorkFolderLinkType::LIBRARY_ITEM, $image->getId(), $user));

        (new ProjectFiling(new InMemoryWorkFolderRepository(), $links, $this->createMock(EntityManagerInterface::class)))
            ->moved($image, $to, $user);

        $left = iterator_to_array($links->filterByResource(WorkFolderLinkType::LIBRARY_ITEM, $image->getId()), false);
        self::assertCount(1, $left);
        self::assertSame($to, $left[0]->getFolder());
    }

    public function testTheProjectStyleJoinsThePromptOnlyWhenTurnedOn(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $user);
        $project->setBrandKit(['colors' => [['name' => 'Rouge', 'hex' => '#b3262e']], 'tone' => 'Chaleureux.',
            'files' => [['id' => '01a1f000-0000-7000-8000-000000000001', 'role' => 'logo']]]);
        $folder = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Visuels', $user))->setParent($project);
        $filing = $this->filing(new InMemoryWorkFolderRepository());

        self::assertSame('A candle', $filing->styledPrompt($this->request($workspace, $user, []), $folder, 'A candle'));
        self::assertSame('A candle', $filing->styledPrompt($this->request($workspace, $user, ['project_style' => '1']), null, 'A candle'));
        // A folder works under its project's style.
        self::assertSame('A candle. Use the brand colours Rouge #B3262E. Mood: Chaleureux.',
            $filing->styledPrompt($this->request($workspace, $user, ['project_style' => '1']), $folder, 'A candle.'));
        self::assertStringEndsWith('Place the brand logo from the reference image discreetly, unchanged.',
            $filing->styledPrompt($this->request($workspace, $user, ['project_style' => '1', 'source_image_ids' => ['01a1f000-0000-7000-8000-000000000001']]), $folder, 'A candle'));
    }

    private function filing(InMemoryWorkFolderRepository $folders): ProjectFiling
    {
        return new ProjectFiling($folders, new InMemoryWorkFolderLinkRepository(), $this->createMock(EntityManagerInterface::class));
    }

    /** @param array<string,mixed> $body */
    private function request(WorkspaceEntity $workspace, UserEntity $user, array $body): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($body);
    }
}
