<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A file already on the CDN, presented as though it had just been uploaded.
 *
 * The mirror image of {@see InputMediaStore}: that one puts a submitted upload
 * *on* the CDN, this one takes a stored file back *off* it. It exists because
 * every generation command speaks `UploadedFileInterface` -- see
 * GenerateImageCommand::image(), GenerateVideoCommand::frame() and
 * GenerateTranscriptionCommand -- while everything the chat can offer as an
 * input is an entity that was stored long ago.
 *
 * Typed against AbstractFileEntity rather than ImageFileEntity on purpose: the
 * transcription tool hands it audio.
 *
 * Known cost: a file passed through here and then through InputMediaStore is
 * written to the CDN a second time, because that store memoizes on the upload
 * object and has no way to recognise its own output. The duplicate keeps
 * `library_item_input_file` honest -- each generation records exactly what it
 * was given -- which is worth more than the bytes.
 */
final class StoredFileUpload implements \Psr\Http\Message\UploadedFileInterface
{
    private ?StreamInterface $stream = null;

    public function __construct(
        private AbstractFileEntity $file,
        private FileService $files,
        private StreamFactoryInterface $streamFactory,
    ) {}

    public function getEntity(): AbstractFileEntity
    {
        return $this->file;
    }

    /**
     * Read lazily and only once. The contents are held in a seekable stream
     * because the providers are inconsistent about rewinding -- see the note
     * on InputMediaStore::read().
     */
    #[Override]
    public function getStream(): StreamInterface
    {
        if ($this->stream === null) {
            $this->stream = $this->streamFactory->createStream(
                $this->files->getFileContents($this->file)
            );
        }

        $this->stream->rewind();

        return $this->stream;
    }

    /**
     * Never valid here: the bytes belong to a stored file that other things
     * still point at. Safe to refuse -- no provider moves an upload. OpenAi's
     * image service reads it back off the CDN, and every other one streams it.
     */
    #[Override]
    public function moveTo(string $targetPath): void
    {
        throw new RuntimeException(
            'A stored file cannot be moved out of the CDN.'
        );
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->file->getSize()->value;
    }

    #[Override]
    public function getError(): int
    {
        return UPLOAD_ERR_OK;
    }

    /**
     * The extension matters rather than the name:
     * GenerateTranscriptionCommandHandler picks the provider's file type out
     * of it with pathinfo(), so a name without one loses the format.
     */
    #[Override]
    public function getClientFilename(): ?string
    {
        $name = $this->file->getMeta('name');

        if (is_string($name) && $name !== '' && str_contains($name, '.')) {
            return $name;
        }

        $ext = $this->file->getExtension();
        $base = $this->file->getId()->getValue()->toString();

        return $ext === '' ? $base : $base . '.' . $ext;
    }

    #[Override]
    public function getClientMediaType(): ?string
    {
        $mime = $this->file->getMeta('mime');

        return is_string($mime) && $mime !== '' ? $mime : null;
    }
}
