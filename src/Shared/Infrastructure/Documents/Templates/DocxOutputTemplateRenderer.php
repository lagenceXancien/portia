<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;

class DocxOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
    ): TemplateRenderResult {
        $inputPath = $this->createTempPath('docx');
        $outputPath = $this->createTempPath('docx');

        try {
            if (file_put_contents($inputPath, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare DOCX output template.');
            }

            $processor = new TemplateProcessor($inputPath);
            $processor->setValues($scalars);

            foreach ($collections as $collection => $rows) {
                if ($rows === []) {
                    continue;
                }

                $mappedRows = [];
                foreach ($rows as $row) {
                    $mappedRow = [];
                    foreach ($row as $field => $value) {
                        $mappedRow[$collection . '.' . $field] = $value;
                    }

                    if ($mappedRow !== []) {
                        $mappedRows[] = $mappedRow;
                    }
                }

                if ($mappedRows === []) {
                    continue;
                }

                $anchor = array_key_first($mappedRows[0]);
                if (!$anchor) {
                    continue;
                }

                $processor->cloneRowAndSetValues($anchor, $mappedRows);
            }

            $processor->saveAs($outputPath);
            $content = file_get_contents($outputPath);

            if ($content === false) {
                throw new RuntimeException('Unable to render DOCX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.docx');
        } finally {
            @unlink($inputPath);
            @unlink($outputPath);
        }
    }

    private function createTempPath(string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary DOCX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            @unlink($path);
            throw new RuntimeException('Unable to prepare a temporary DOCX path.');
        }

        return $target;
    }
}
