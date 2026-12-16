<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Import\Domain\Entities\ImportJobEntity;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

/**
 * Keeps the files present in an export in the private storage of the
 * application and describes them as file entities, images with their size,
 * so that a message can show them again.
 */
final class ChatGptAttachmentStore
{
    private ChatGptImageFile $images;

    public function __construct(private PrivateStorageInterface $storage, ?ChatGptImageFile $images = null)
    {
        $this->images = $images ?? new ChatGptImageFile();
    }

    /** @return list<AbstractFileEntity> The files of the message that the export holds */
    public function filesOf(
        ImportedMessage $message,
        ImportJobEntity $job,
        string $conversationId,
        string $directory,
    ): array {
        $files = [];
        foreach ($message->attachments(ImportedAttachment::LOCAL) as $attachment) {
            $files[] = $this->store($attachment, $job, $conversationId, $directory);
        }

        return $files;
    }

    private function store(
        ImportedAttachment $attachment,
        ImportJobEntity $job,
        string $conversationId,
        string $directory,
    ): AbstractFileEntity {
        $bytes = (string) file_get_contents($directory . '/' . $attachment->localPath);
        $key = sprintf(
            'imports/chatgpt/%s/%s/%s/%s',
            $job->getWorkspace()->getId()->getValue()->toString(),
            $job->getId()->getValue()->toString(),
            $conversationId,
            $this->objectName((string) $attachment->localPath),
        );
        $this->storage->write($key, $bytes);
        $storage = new Storage(PrivateStorageInterface::LOOKUP_KEY);
        $objectKey = new ObjectKey($key);
        $url = new Url();
        $size = new Size(strlen($bytes));

        $image = $attachment->isImage() ? $this->images->describe($bytes, $storage, $objectKey, $url, $size) : null;

        return $image ?? new FileEntity($storage, $objectKey, $url, $size);
    }

    /**
     * A name the object storage accepts: the export names some files after a
     * URL, with characters an object key refuses. The original name is kept
     * as far as possible and a short hash keeps two cleaned names apart.
     */
    private function objectName(string $localPath): string
    {
        $name = basename($localPath);
        $extension = strtolower((string) preg_replace('/[^a-z0-9]/i', '', pathinfo($name, PATHINFO_EXTENSION)));
        $stem = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($name, PATHINFO_FILENAME)), '-.');
        $stem = mb_substr($stem !== '' ? $stem : 'file', 0, 60);

        return substr(sha1($localPath), 0, 8) . '-' . $stem . ($extension !== '' ? '.' . $extension : '');
    }
}
