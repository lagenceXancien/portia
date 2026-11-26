<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Shared\Infrastructure\Documents\DocxGenerator;

/**
 * What a library item hands to SharePoint (AX Brain and SharePoint, lot
 * 6): a Studio's output file as it is, a page of the editor as a Word
 * document. The name comes from the item's title.
 */
final class LibraryItemFiling
{
    private const MIME = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'md' => 'text/markdown',
        'txt' => 'text/plain',
    ];

    public function __construct(
        private FileService $files,
        private DocxGenerator $word = new DocxGenerator(),
    ) {
    }

    /** @throws SharePointFilingRefusedException when the item has nothing to send */
    public function source(AbstractLibraryItemEntity $item): SharePointFileSource
    {
        if ($item instanceof DocumentEntity) {
            return $this->word($item);
        }
        $file = method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
        if (!$file instanceof AbstractFileEntity) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::ITEM_HAS_NO_FILE);
        }
        $extension = $file->getExtension();
        $stream = $this->files->getFileStream($file);

        return new SharePointFileSource(
            $this->name($item, $extension),
            self::MIME[$extension] ?? 'application/octet-stream',
            is_resource($stream) ? $stream : false,
        );
    }

    /** A page of the editor leaves as Word: the title, then its text. */
    private function word(DocumentEntity $page): SharePointFileSource
    {
        $title = trim((string) $page->getTitle()->value);
        $content = trim((string) $page->getContent()->value);
        if ($content === '') {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::ITEM_HAS_NO_FILE);
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new SharePointFilingRefusedException(SharePointFilingRefusedException::ITEM_HAS_NO_FILE);
        }
        fwrite($stream, $this->word->generate($title, $content));
        rewind($stream);

        return new SharePointFileSource($this->name($page, 'docx'), self::MIME['docx'], $stream);
    }

    /** The title as a file name SharePoint accepts, with the file's extension. */
    public function name(AbstractLibraryItemEntity $item, string $extension): string
    {
        $title = trim((string) $item->getTitle()->value);
        if ($title !== '' && strtolower(pathinfo($title, PATHINFO_EXTENSION)) === $extension) {
            $title = (string) pathinfo($title, PATHINFO_FILENAME);
        }
        $title = trim((string) preg_replace('/[\\\\\/:*?"<>|#%]+/', '-', $title), " .\t");
        $title = trim(mb_substr($title, 0, 200));

        return ($title !== '' ? $title : 'avatawork-' . substr((string) $item->getId(), 0, 8)) . '.' . $extension;
    }
}
