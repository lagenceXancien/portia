<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\DeleteLibraryItemCommandHandler;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Model;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/**
 * Decision of 25/11: the private copies Remix keeps of a generation's
 * reference videos and sounds (InputMediaStore, #284) go with the creation.
 * They are input files of the item, which the delete handler walks.
 */
final class DeleteCreationReferenceCopiesTest extends TestCase
{
    public function testDeletingAVideoDeletesTheCopyOfItsReferenceVideo(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $video = new VideoEntity($workspace, $user, new Model('bytedance/seedance-2.5'));
        $copy = new FileEntity(
            new Storage('cdn'),
            new ObjectKey('uploads/reference-video.mp4'),
            new Url('https://cdn.example.test/uploads/reference-video.mp4'),
            new Size(1024),
        );
        $copy->addMeta('slot', 'media_reference_videos');
        $video->addInputFile($copy);

        $deleted = [];
        $files = $this->createMock(FileService::class);
        $files->method('delete')->willReturnCallback(function (AbstractFileEntity $file) use (&$deleted): void {
            $deleted[] = $file->getObjectKey()->value;
        });

        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->expects(self::once())->method('remove')->with($video);

        (new DeleteLibraryItemCommandHandler($repo, $this->createMock(VectorStoreInterface::class), $files))
            ->handle(new DeleteLibraryItemCommand($video));

        self::assertContains('uploads/reference-video.mp4', $deleted);
    }
}
