<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader\Readers;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\DocumentReaderInterface;
use Override;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Reader\AbstractReader;
use PhpOffice\PhpWord\Writer\HTML as HtmlWriter;
use Presentation\Services\HtmlToMarkdown;
use Throwable;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class WordDocumentReader implements DocumentReaderInterface
{
    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    private const SUPPORTED_IDENTIFIERS = [
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.oasis.opendocument.text',
        'doc',
        'docx',
        'odt'
    ];

    #[Override]
    public function supports(string $identifier): bool
    {
        $identifier = strtolower(trim($identifier));

        // Extract MIME type (strip charset and other parameters)
        $mimeType = trim(explode(';', $identifier)[0]);

        return in_array($mimeType, self::SUPPORTED_IDENTIFIERS, true);
    }

    #[Override]
    public function read(string $contents, ?int $max = null): string
    {
        $temporaryFile = $this->files()->temporaryFile('PHPWord');
        file_put_contents($temporaryFile, $contents);

        try {
            $reader = IOFactory::createReader(self::format($contents));
            if ($reader instanceof AbstractReader) {
                // Only its words are read: its pictures would weigh on the memory for nothing.
                $reader->setImageLoading(false);
            }
            $doc = $reader->load($temporaryFile);
            $fullText = $this->markdown($doc);
            // What the converter cannot follow is still read, without its shape.
            foreach ($fullText === '' ? $doc->getSections() : [] as $section) {
                $fullText .= $this->extractTextFromDocxNode($section);
            }
        } catch (Throwable $th) {
            throw new UnreadableDocumentException(
                message: $th->getMessage(),
                previous: $th
            );
        } finally {
            $this->files()->removeFile($temporaryFile, FileRemovalPurpose::TEMPORARY);
        }

        return is_null($max) ? $fullText : mb_substr($fullText, 0, $max);
    }

    /** Word, ODT or the former .doc, by the first bytes: the name of the file is not known here. */
    private static function format(string $contents): string
    {
        return match (true) {
            str_starts_with($contents, "\xD0\xCF\x11\xE0") => 'MsDoc',
            str_contains(substr($contents, 0, 200), 'opendocument.text') => 'ODText',
            default => 'Word2007',
        };
    }

    /** Headings, lists and tables kept: on one line, the rows of an invoice could not be told apart (25/12). */
    private function markdown(PhpWord $document): string
    {
        try {
            return (new HtmlToMarkdown())->convert((new HtmlWriter($document))->getContent());
        } catch (Throwable) {
            return '';
        }
    }

    private function extractTextFromDocxNode(Section|AbstractElement $section): string
    {
        $text = '';
        if (method_exists($section, 'getElements')) {
            foreach ($section->getElements() as $childSection) {
                $text = $this->concatenate($text, $this->extractTextFromDocxNode($childSection));
            }
        } elseif (method_exists($section, 'getRows')) {
            foreach ($section->getRows() as $row) {
                $text = $this->concatenate($text, $this->extractTextFromDocxNode($row));
            }
        } elseif (method_exists($section, 'getCells')) {
            foreach ($section->getCells() as $cell) {
                $text = $this->concatenate($text, $this->extractTextFromDocxNode($cell));
            }
        } elseif (method_exists($section, 'getText')) {
            $text = $this->concatenate($text, $this->toString($section->getText()));
        }

        return $text;
    }

    private function concatenate(string $text1, string $text2): string
    {
        if ($text1 === '') {
            return $text2;
        }

        if (str_ends_with($text1, ' ')) {
            return $text1 . $text2;
        }

        if (str_starts_with($text2, ' ')) {
            return $text1 . $text2;
        }

        return $text1 . ' ' . $text2;
    }

    /**
     * @param  array<string>|string|null  $text
     */
    private function toString(array|null|string $text): string
    {
        if ($text === null) {
            return '';
        }

        if (is_array($text)) {
            return implode(' ', $text);
        }

        return $text;
    }
}
