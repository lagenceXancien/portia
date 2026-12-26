<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader\Readers;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\DocumentReaderInterface;
use DOMDocument;
use DOMXPath;
use Override;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use ZipArchive;

/** What the slides of a PowerPoint say, slide after slide: its shapes and pictures are not read. */
class PresentationDocumentReader implements DocumentReaderInterface
{
    private const SUPPORTED_IDENTIFIERS = [
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'pptx',
    ];
    private const SLIDES = 300;
    private const SLIDE_BYTES = 4 * 1024 * 1024;

    #[Override]
    public function supports(string $identifier): bool
    {
        return in_array(trim(explode(';', strtolower($identifier))[0]), self::SUPPORTED_IDENTIFIERS, true);
    }

    #[Override]
    public function read(string $contents, ?int $max = null): string
    {
        $files = new SafeFileRemover();
        $path = $files->temporaryFile('Slides');
        file_put_contents($path, $contents);
        $archive = new ZipArchive();
        try {
            if ($archive->open($path) !== true) {
                throw new UnreadableDocumentException('presentation_unreadable');
            }
            $text = $this->slides($archive);
            $archive->close();
        } finally {
            $files->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }

        return $max === null ? $text : mb_substr($text, 0, $max);
    }

    private function slides(ZipArchive $archive): string
    {
        $slides = [];
        for ($number = 1; $number <= self::SLIDES; $number++) {
            $name = "ppt/slides/slide$number.xml";
            $size = $archive->statName($name)['size'] ?? null;
            if ($size === null) {
                break;
            }
            $lines = $size > self::SLIDE_BYTES ? [] : $this->lines((string) $archive->getFromName($name));
            $slides[] = implode("\n", ["## $number", ...$lines]);
        }

        return implode("\n\n", $slides);
    }

    /** @return list<string> one line per paragraph */
    private function lines(string $xml): array
    {
        $document = new DOMDocument();
        // No slide declares a document type: one that does is trying something.
        if (stripos($xml, '<!DOCTYPE') !== false || !@$document->loadXML($xml, LIBXML_NONET)) {
            return [];
        }
        $lines = [];
        foreach ((new DOMXPath($document))->query('//*[local-name()="p"]') ?: [] as $paragraph) {
            $words = trim($paragraph->textContent);
            if ($words !== '') {
                $lines[] = $words;
            }
        }

        return $lines;
    }
}
