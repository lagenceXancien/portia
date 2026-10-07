<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use RuntimeException;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class PptxOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
    ): TemplateRenderResult {
        $path = $this->createTempPath('pptx');
        $zip = new ZipArchive();
        $zipIsOpen = false;

        try {
            if (file_put_contents($path, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare PPTX output template.');
            }

            if ($zip->open($path) !== true) {
                throw new RuntimeException('Unable to open PPTX output template.');
            }
            $zipIsOpen = true;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                if (!is_string($name) || !preg_match('#^ppt/(slides|notesSlides)/.+\.xml$#', $name)) {
                    continue;
                }

                $contents = $zip->getFromIndex($index);
                if (!is_string($contents)) {
                    continue;
                }

                $contents = preg_replace('/\$\{([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\}/', '', $contents) ?? $contents;
                $contents = preg_replace_callback(
                    '/\$\{([a-zA-Z0-9_]+)\}/',
                    static function (array $matches) use ($scalars): string {
                        return htmlspecialchars(
                            $scalars[$matches[1]] ?? '',
                            ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE,
                            'UTF-8'
                        );
                    },
                    $contents
                ) ?? $contents;

                $zip->addFromString($name, $contents);
            }

            if (!$zip->close()) {
                throw new RuntimeException('Unable to finalize PPTX output template.');
            }
            $zipIsOpen = false;

            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('Unable to render PPTX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.pptx');
        } finally {
            if ($zipIsOpen) {
                $zip->close();
            }

            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function createTempPath(string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary PPTX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to prepare a temporary PPTX path.');
        }

        return $target;
    }
}
