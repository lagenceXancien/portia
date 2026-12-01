<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Resources\Api\MediaDownloadName;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(
    path: '/library/[conversations|transcriptions|isolated-voices|documents|images|videos:type]'
        . '/[uuid:itemId]/files/[uuid:fileId]/content',
    method: RequestMethod::GET,
)]
final class DownloadLibraryFileRequestHandler extends Api implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $access,
        private FileService $files,
        private ?WorkFolderAccessControl $folders = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand(
                $request->getAttribute('itemId')
            ));
        } catch (LibraryItemNotFoundException $error) {
            throw new NotFoundException(previous: $error);
        }

        if (
            !$this->matchesType(
                $item,
                (string) $request->getAttribute('type'),
            )
        ) {
            throw new NotFoundException();
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->access->denyUnlessGranted(
            Permission::LIBRARY_ITEM_READ,
            $user,
            $item,
        );

        $file = $this->findFile(
            $item,
            (string) $request->getAttribute('fileId'),
        );
        if ($file === null) {
            throw new NotFoundException();
        }

        // A creation is named by the one rule (project, title, date, rank) and is
        // streamed, never loaded whole: a video can be large.
        if ($item instanceof ImageEntity || $item instanceof VideoEntity) {
            $outputs = $item instanceof ImageEntity ? $item->getOutputFiles() : [$item->getOutputFile()];
            $rank = array_search($file, $outputs, true);

            return new PrivateFileResponse(
                $this->files->getFileStream($file),
                MediaDownloadName::of(
                    $item,
                    $file,
                    $item instanceof ImageEntity && count($outputs) > 1 ? $rank + 1 : null,
                    $user,
                    $this->folders,
                ),
                false,
            );
        }

        return new PrivateFileResponse(
            $item instanceof \Ai\Domain\Entities\DocumentEntity ? $this->files->getFileStream($file) : $this->files->getFileContents($file),
            self::filename($item, basename($file->getObjectKey()->value)),
        );
    }

    /**
     * La clé de stockage est en ASCII ; le titre d'un fichier déposé ou livré
     * garde son nom d'origine (« synthèse.md »). Le titre n'est repris que s'il
     * porte la même extension : un titre libre ne devient pas un nom de fichier.
     */
    public static function filename(AbstractLibraryItemEntity $item, string $key): string
    {
        $title = trim((string) $item->getTitle()->value);
        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));

        return $title !== '' && $extension !== '' && strtolower(pathinfo($title, PATHINFO_EXTENSION)) === $extension
            ? $title
            : $key;
    }

    private function matchesType(
        mixed $item,
        string $type,
    ): bool {
        return match ($type) {
            'documents' => $item instanceof \Ai\Domain\Entities\DocumentEntity,
            'conversations' => $item instanceof ConversationEntity,
            'transcriptions' => $item instanceof TranscriptionEntity,
            'isolated-voices' => $item instanceof IsolatedVoiceEntity,
            'images' => $item instanceof ImageEntity,
            'videos' => $item instanceof VideoEntity,
            default => false,
        };
    }

    private function findFile(
        AbstractLibraryItemEntity $item,
        string $fileId,
    ): ?AbstractFileEntity {
        // The output of a creation, not what it was made from: an input file
        // belongs to its own item and its own rights.
        $files = match (true) {
            $item instanceof ImageEntity => $item->getOutputFiles(),
            $item instanceof VideoEntity => array_filter([$item->getOutputFile()]),
            default => $item->getFiles(),
        };

        foreach ($files as $file) {
            if ((string) $file->getId() === $fileId) {
                return $file;
            }
        }

        return null;
    }
}
