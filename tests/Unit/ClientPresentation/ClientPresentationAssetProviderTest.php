<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Visibility;
use ArrayIterator;
use Assistant\Domain\Repositories\AssistantRepositoryInterface;
use ClientPresentation\Application\Services\ClientPresentationAssetProvider;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderLinkResolver;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class ClientPresentationAssetProviderTest extends TestCase
{
    public function testPrivateTaskDocumentIsNotExposedAsPresentationAsset(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $owner);
        $document = Fixtures::document($workspace, $owner, 'PRIVATE-PRESENTATION-TITLE');
        $document->setVisibility(Visibility::PRIVATE);
        $document->setContent(new Content('PRIVATE-PRESENTATION-CONTENT'));
        $task = (new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner))
            ->setDescription('Visible task description.');

        $asset = $this->provider(task: $task)->assetsForFolder($folder)[0];
        $serialized = json_encode($asset, JSON_THROW_ON_ERROR);

        self::assertSame('task', $asset['type']);
        self::assertNull($asset['preview_url']);
        self::assertNull($asset['metadata']['document_id']);
        self::assertNull($asset['metadata']['document_title']);
        self::assertStringNotContainsString('PRIVATE-PRESENTATION-TITLE', $serialized);
        self::assertStringNotContainsString('PRIVATE-PRESENTATION-CONTENT', $serialized);
    }

    public function testWorkspaceTaskDocumentKeepsPresentationPreview(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $owner);
        $document = Fixtures::document($workspace, $owner, 'Shared task document');
        $document->setVisibility(Visibility::WORKSPACE);
        $task = new WorkFolderTaskEntity($folder, 'Visible project task', $document, $owner);

        $asset = $this->provider(task: $task)->assetsForFolder($folder, $owner)[0];

        self::assertSame('/app/editor/' . (string) $document->getId(), $asset['preview_url']);
        self::assertSame((string) $document->getId(), $asset['metadata']['document_id']);
        self::assertSame('Shared task document', $asset['metadata']['document_title']);

        $document->setVisibility(Visibility::PUBLIC);
        $publicAsset = $this->provider(task: $task)->assetsForFolder($folder, $owner)[0];
        self::assertSame('/app/editor/' . (string) $document->getId(), $publicAsset['preview_url']);
    }

    public function testPrivateLinkedLibraryItemIsAvailableToItsAuthorizedViewer(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $image = Fixtures::image($workspace, $owner, 'Private moodboard');
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::LIBRARY_ITEM,
            $image->getId(),
            $owner,
        );
        $provider = $this->provider(link: $link, libraryItem: $image);

        self::assertSame([], $provider->assetsForFolder($folder));

        $assets = $provider->assetsForFolder($folder, $owner);
        self::assertCount(1, $assets);
        self::assertSame('image', $assets[0]['type']);
        self::assertSame('attachment', $assets[0]['presentation_mode']);
        self::assertSame('Private moodboard', $assets[0]['title']);
    }

    public function testEveryMemoryItemIsExposedAsNativeTextWithoutTruncation(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $body = str_repeat('Contenu de présentation. ', 400);
        $item = (new WorkFolderItemEntity(
            $folder,
            WorkFolderItemType::ARTIFACT,
            'Synthèse stratégique',
            $owner,
        ))->setBody($body);

        $asset = $this->provider(item: $item)->assetsForFolder($folder, $owner)[0];

        self::assertSame('native_text', $asset['presentation_mode']);
        self::assertSame(trim($body), $asset['metadata']['text']);
        self::assertGreaterThan(6000, strlen($asset['metadata']['text']));
    }

    public function testLinkedConversationBecomesNativePresentationText(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Agence X', $owner);
        $conversation = Fixtures::conversation($workspace, $owner);
        Fixtures::userMessage($conversation, $owner, 'Préparer la recommandation créative.');
        $link = new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::CONVERSATION,
            $conversation->getId(),
            $owner,
        );

        $asset = $this->provider(link: $link, libraryItem: $conversation)
            ->assetsForFolder($folder, $owner)[0];

        self::assertSame('conversation', $asset['type']);
        self::assertSame('native_text', $asset['presentation_mode']);
        self::assertStringContainsString('Préparer la recommandation créative.', $asset['metadata']['text']);
    }

    public function testLinkedVisualStudioCanvasIsAvailableAsAttachment(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Brand launch', $owner);
        $project = new VisualStudioProjectEntity($workspace, $owner, 'Moodboard canvas', [
            'nodes' => [['id' => 'node-a'], ['id' => 'node-b']],
            'edges' => [['id' => 'edge-a']],
        ]);
        $project->setMetadata(['work_folder_id' => (string) $folder->getId()]);

        $projects = $this->createMock(VisualStudioProjectRepositoryInterface::class);
        $projects->method('filterByWorkspace')->willReturnSelf();
        $projects->method('filterByUser')->willReturnSelf();
        $projects->method('filterByStatus')->willReturnSelf();
        $projects->method('sortByUpdated')->willReturnSelf();
        $projects->method('getIterator')->willReturn(new ArrayIterator([$project]));

        $asset = $this->provider(visualStudioProjects: $projects)
            ->assetsForFolder($folder, $owner)[0];

        self::assertSame('visual_studio', $asset['type']);
        self::assertSame('attachment', $asset['presentation_mode']);
        self::assertSame(2, $asset['metadata']['nodes_count']);
        self::assertSame(1, $asset['metadata']['edges_count']);
    }

    /** 22/11: a creation filed in the project without a link shows too; once, and only to whoever may read it. */
    public function testCreationsFiledInTheProjectShowWithoutALink(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo', $owner);
        $filed = Fixtures::document($workspace, $owner, 'Brief filed');
        $filed->setWorkFolder($folder);
        $hidden = Fixtures::document($workspace, $owner, 'Not for you');
        $hidden->setWorkFolder($folder);
        $elsewhere = Fixtures::document($workspace, $owner, 'Another project');
        $access = $this->createStub(LibraryItemAccessControl::class);
        $access->method('isGranted')->willReturnCallback(static fn ($permission, $user, $item): bool => $item !== $hidden);

        $assets = $this->provider(libraryItems: [$filed, $hidden, $elsewhere], access: $access)->assetsForFolder($folder, $owner);

        self::assertSame(['library:' . $filed->getId()], array_column($assets, 'id'));
        self::assertSame('Brief filed', $assets[0]['title']);
        self::assertSame([], $this->provider(libraryItems: [$filed], access: $access)->assetsForFolder($folder), 'no viewer, nothing read');
    }

    /** 08/12: a process files the brief in a subfolder of the project; the presentation reads it there too. */
    public function testCreationsFiledInASubfolderShowToo(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Atelier', $owner);
        $brief = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, '1. Brief', $owner);
        $brief->setParent($project);
        $folders = new \Tests\Support\InMemoryWorkFolderRepository();
        $folders->add($project)->add($brief);
        $filed = Fixtures::document($workspace, $owner, 'Brief');
        $filed->setWorkFolder($brief);
        $access = $this->createStub(LibraryItemAccessControl::class);
        $access->method('isGranted')->willReturn(true);

        $assets = $this->provider(libraryItems: [$filed], access: $access, folders: $folders)->assetsForFolder($project, $owner);

        self::assertContains('library:' . $filed->getId(), array_column($assets, 'id'));
    }

    private function provider(
        ?WorkFolderTaskEntity $task = null,
        ?WorkFolderItemEntity $item = null,
        ?WorkFolderLinkEntity $link = null,
        ?AbstractLibraryItemEntity $libraryItem = null,
        ?VisualStudioProjectRepositoryInterface $visualStudioProjects = null,
        array $libraryItems = [],
        ?LibraryItemAccessControl $access = null,
        ?\WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface $folders = null,
    ): ClientPresentationAssetProvider {
        $library = new InMemoryLibraryItemRepository();
        foreach ([...$libraryItems, ...($libraryItem !== null ? [$libraryItem] : [])] as $one) {
            $library->add($one);
        }
        $libraryItems = $library;

        $tasks = new InMemoryWorkFolderTaskRepository();
        if ($task !== null) {
            $tasks->add($task);
        }

        $items = new InMemoryWorkFolderItemRepository();
        if ($item !== null) {
            $items->add($item);
        }

        $links = new InMemoryWorkFolderLinkRepository();
        if ($link !== null) {
            $links->add($link);
        }

        $dataUnits = $this->createStub(DataUnitRepositoryInterface::class);

        return new ClientPresentationAssetProvider(
            $items,
            $links,
            $tasks,
            $libraryItems,
            new WorkFolderLinkResolver(
                $libraryItems,
                $dataUnits,
                $this->createStub(AssistantRepositoryInterface::class)
            ),
            $dataUnits,
            $visualStudioProjects,
            folders: $folders,
            access: $access,
        );
    }
}
