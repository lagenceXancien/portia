<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

/**
 * The text of a file brought into a document, as Markdown: read the same way whether it fills the page open in
 * the editor or becomes a new page of a project (recette 11/12: a Word file dropped on a project made an empty page).
 */
class EditorFileImport
{
    private const EXTENSIONS = ['md', 'markdown', 'txt', 'doc', 'docx', 'odt', 'pdf', 'html', 'htm'];
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_CHARACTERS = 200_000;

    public function __construct(
        private DocumentReader $reader,
        private HtmlToMarkdown $markdown = new HtmlToMarkdown(),
        private SafeFileRemover $files = new SafeFileRemover(),
    ) {
    }

    /** @return array{markdown:string,truncated:bool} */
    public function read(mixed $file): array
    {
        $extension = $file instanceof UploadedFileInterface
            ? strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION))
            : '';
        if (
            !$file instanceof UploadedFileInterface
            || $file->getError() !== UPLOAD_ERR_OK
            || !in_array($extension, self::EXTENSIONS, true)
            || (int) $file->getSize() > self::MAX_BYTES
        ) {
            throw $this->unreadable();
        }

        $bytes = (string) $file->getStream();
        try {
            // Word and HTML keep their headings, lists and tables (r09); a PDF stays text.
            $text = match (true) {
                in_array($extension, ['md', 'markdown', 'txt'], true) => $bytes,
                in_array($extension, ['html', 'htm'], true) => $this->markdown->convert($bytes),
                in_array($extension, ['doc', 'docx', 'odt'], true) => $this->wordMarkdown($bytes, $extension)
                    ?? (string) $this->reader->read($bytes, $extension),
                default => (string) $this->reader->read($bytes, $extension),
            };
        } catch (UnreadableDocumentException $th) {
            throw $this->unreadable($th);
        }

        if (!mb_check_encoding($text, 'UTF-8') || trim($text) === '') {
            throw $this->unreadable();
        }

        // Cut, and said so (r09): the page used to end mid-sentence without a word.
        $truncated = mb_strlen($text) > self::MAX_CHARACTERS;

        return ['markdown' => $truncated ? mb_substr($text, 0, self::MAX_CHARACTERS) : $text, 'truncated' => $truncated];
    }

    /** A Word or ODT file through PhpWord's HTML, as Markdown; null when PhpWord can't read it. */
    private function wordMarkdown(string $bytes, string $extension): ?string
    {
        $base = (string) $this->files->temporaryFile('import');
        $file = $base . '.' . $extension;
        file_put_contents($file, $bytes);
        try {
            $document = \PhpOffice\PhpWord\IOFactory::load($file, match ($extension) { 'odt' => 'ODText', 'doc' => 'MsDoc', default => 'Word2007' });
            $html = (string) \PhpOffice\PhpWord\IOFactory::createWriter($document, 'HTML')->getContent();
            $markdown = $this->markdown->convert($html);

            return trim($markdown) === '' ? null : $markdown;
        } catch (\Throwable) {
            return null;
        } finally {
            $this->files->removeFile($file, FileRemovalPurpose::TEMPORARY);
            $this->files->removeFile($base, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function unreadable(?\Throwable $previous = null): HttpException
    {
        return new HttpException(
            message: __('This file could not be read. Try a Word, PDF, Markdown or text file.'),
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            previous: $previous,
            errorCode: 'unreadable_document',
        );
    }
}
