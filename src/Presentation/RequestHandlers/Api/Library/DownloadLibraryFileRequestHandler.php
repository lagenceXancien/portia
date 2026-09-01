<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(
    path: '/library/[conversations|transcriptions|isolated-voices:type]'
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

        return new PrivateFileResponse(
            $this->files->getFileContents($file),
            basename($file->getObjectKey()->value),
        );
    }

    private function matchesType(
        mixed $item,
        string $type,
    ): bool {
        return match ($type) {
            'conversations' => $item instanceof ConversationEntity,
            'transcriptions' => $item instanceof TranscriptionEntity,
            'isolated-voices' => $item instanceof IsolatedVoiceEntity,
            default => false,
        };
    }

    private function findFile(
        AbstractLibraryItemEntity $item,
        string $fileId,
    ): ?AbstractFileEntity {
        foreach ($item->getFiles() as $file) {
            if ((string) $file->getId() === $fileId) {
                return $file;
            }
        }

        return null;
    }
}
