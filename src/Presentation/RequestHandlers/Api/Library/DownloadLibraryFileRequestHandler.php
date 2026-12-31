<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use AgentWork\Application\MissionArtifacts;
use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\BatchRank;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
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
use Presentation\Response\JsonResponse;
use Presentation\Response\PrivateFileResponse;
use Presentation\Services\EditorAssetAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(
    path: '/library/[conversations|transcriptions|isolated-voices|documents|images|videos|compositions:type]'
        . '/[uuid:itemId]/files/[uuid:fileId]/content',
    method: RequestMethod::GET,
)]
#[Route(path: '/library/documents/[uuid:itemId]/files/[uuid:fileId]/text', method: RequestMethod::GET)]
final class DownloadLibraryFileRequestHandler extends Api implements
    RequestHandlerInterface
{
    /** Characters of a file its page shows: its beginning, the file has the rest. */
    private const SHOWN = 40000;

    /** Bytes of a file whose words are read for its page. */
    private const READ = 10 * 1024 * 1024;

    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $access,
        private FileService $files,
        private EditorAssetAccess $assets,
        private ?DocumentReader $reader = null,
        private ?WorkFolderAccessControl $folders = null,
        private ?BatchRank $batches = null,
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
                (string) $request->getAttribute('type', 'documents'),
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
        if (str_ends_with($request->getUri()->getPath(), '/text')) {
            return new JsonResponse(['data' => $this->words($file, $user->getLanguage()->value)]);
        }

        if ($item instanceof ImageEntity || $item instanceof VideoEntity || $item instanceof CompositionEntity) {
            return $this->creation($item, $file, $user);
        }

        return new PrivateFileResponse(
            match (true) {
                !$item instanceof DocumentEntity => $this->files->getFileContents($file),
                self::says($item, $file) => $this->assets->contentFor($item, $user),
                default => $this->files->getFileStream($file),
            },
            self::filename($item, basename($file->getObjectKey()->value)),
        );
    }

    /**
     * A creation is named by the one rule (project, title, date, rank) and is
     * streamed, never loaded whole: a video can be large. Its cover takes the
     * same name, « cover » in the rank's place (#718).
     *
     * @SuppressWarnings(PHPMD.StaticAccess) the naming rule is shared with the JSON resources
     */
    private function creation(
        ImageEntity|VideoEntity|CompositionEntity $item,
        AbstractFileEntity $file,
        UserEntity $user,
    ): PrivateFileResponse {
        $cover = !$item instanceof ImageEntity && $item->getCoverImage() === $file;
        $rank = $cover ? null : MediaDownloadName::rank($item, $file, $this->batches);

        return new PrivateFileResponse(
            $this->files->getFileStream($file),
            MediaDownloadName::of($item, $file, $rank, $user, $this->folders, $cover),
            false,
        );
    }

    /** @return array{text:string,more:bool} what the file says, '' when it cannot be read */
    private function words(AbstractFileEntity $file, ?string $locale): array
    {
        $kind = pathinfo($file->getObjectKey()->value, PATHINFO_EXTENSION);
        $text = $this->reader === null || $file->getSize()->value > self::READ
            ? ''
            : $this->reader->words($this->files->getFileContents($file), $kind, self::SHOWN + 1, $locale);

        return ['text' => mb_substr($text, 0, self::SHOWN), 'more' => mb_strlen($text) > self::SHOWN];
    }

    /**
     * Whether this file stands for the document's own text: an Agent's text deliverable says what it says today,
     * the person's corrections included. Its former versions stay as they were handed over.
     */
    public static function says(DocumentEntity $document, AbstractFileEntity $file): bool
    {
        return $file === $document->getAttachment() && $document->getSourceFile() === null;
    }

    /**
     * La clé de stockage est en ASCII ; le titre d'un fichier déposé ou livré
     * garde son nom d'origine (« synthèse.md »). Le titre n'est repris que s'il
     * porte la même extension : un titre libre ne devient pas un nom de fichier.
     * A text goes by its title alone (25/12): its file takes the extension back.
     */
    public static function filename(AbstractLibraryItemEntity $item, string $key): string
    {
        $title = trim((string) $item->getTitle()->value);
        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));

        if ($title === '' || $extension === '') {
            return $key;
        }
        if (strtolower(pathinfo($title, PATHINFO_EXTENSION)) === $extension) {
            return $title;
        }
        $named = $title . '.' . $extension;

        return strcasecmp(MissionArtifacts::objectName($named, ''), $key) === 0 ? $named : $key;
    }

    private function matchesType(
        mixed $item,
        string $type,
    ): bool {
        return match ($type) {
            'documents' => $item instanceof DocumentEntity,
            'conversations' => $item instanceof ConversationEntity,
            'transcriptions' => $item instanceof TranscriptionEntity,
            'isolated-voices' => $item instanceof IsolatedVoiceEntity,
            'images' => $item instanceof ImageEntity,
            'videos' => $item instanceof VideoEntity,
            'compositions' => $item instanceof CompositionEntity,
            default => false,
        };
    }

    private function findFile(
        AbstractLibraryItemEntity $item,
        string $fileId,
    ): ?AbstractFileEntity {
        // The output of a creation and its cover, not what it was made from: an
        // input file belongs to its own item and its own rights. A music gives
        // its cover only (#718): its sound is not named by this rule.
        $files = match (true) {
            $item instanceof ImageEntity => $item->getOutputFiles(),
            $item instanceof VideoEntity => array_filter([$item->getOutputFile(), $item->getCoverImage()]),
            $item instanceof CompositionEntity => array_filter([$item->getCoverImage()]),
            default => $item->getFiles(),
        };

        foreach ($files as $file) {
            if ((string) $file->getId() === $fileId) {
                return $file;
            }
        }

        // The version before of an Agent's deliverable, still offered by the answer that handed it over.
        return $item instanceof DocumentEntity ? $item->getFormerFiles()[$fileId] ?? null : null;
    }
}
