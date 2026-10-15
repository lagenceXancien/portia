<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class XlsxOutputTemplateRenderer implements OutputTemplateRendererInterface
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
        $inputPath = $this->createTempPath('xlsx');
        $outputPath = $this->createTempPath('xlsx');

        try {
            if (file_put_contents($inputPath, $templateContents) === false) {
                throw new RuntimeException('Unable to prepare XLSX output template.');
            }

            $spreadsheet = IOFactory::load($inputPath);
            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                $this->renderSheet($sheet, $scalars, $collections);
            }

            $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
            $writer->save($outputPath);

            $content = file_get_contents($outputPath);
            if ($content === false) {
                throw new RuntimeException('Unable to render XLSX output template.');
            }

            return new TemplateRenderResult($content, $downloadName . '.xlsx');
        } finally {
            $this->files()->removeFile($inputPath, FileRemovalPurpose::TEMPORARY);
            $this->files()->removeFile($outputPath, FileRemovalPurpose::TEMPORARY);
        }
    }

    /**
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    private function renderSheet(Worksheet $sheet, array $scalars, array $collections): void
    {
        $highestColumnIndex = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        for ($row = 1; $row <= $sheet->getHighestRow(); $row++) {
            $collectionName = $this->detectCollectionRow($sheet, $row, $highestColumnIndex);

            if (!$collectionName || !array_key_exists($collectionName, $collections)) {
                $this->replaceScalarTokensInRow($sheet, $row, $highestColumnIndex, $scalars);
                continue;
            }

            $templateValues = $this->captureRowValues($sheet, $row, $highestColumnIndex);
            $collectionRows = $collections[$collectionName];

            if (count($collectionRows) > 1) {
                $sheet->insertNewRowBefore($row + 1, count($collectionRows) - 1);
            }

            $iterations = max(count($collectionRows), 1);
            for ($offset = 0; $offset < $iterations; $offset++) {
                $targetRow = $row + $offset;
                $rowData = $collectionRows[$offset] ?? [];

                if ($offset > 0) {
                    $this->copyRowFormatting($sheet, $row, $targetRow, $highestColumnIndex);
                }

                foreach ($templateValues as $columnIndex => $value) {
                    $coordinate = Coordinate::stringFromColumnIndex($columnIndex) . $targetRow;
                    $this->writeRendered(
                        $sheet->getCell($coordinate),
                        $value,
                        $this->replaceCollectionTokens(
                            $this->replaceScalarTokens($value, $scalars),
                            $collectionName,
                            $rowData
                        )
                    );
                }
            }

            $row += $iterations - 1;
        }
    }

    /**
     * @return array<int,string>
     */
    private function captureRowValues(Worksheet $sheet, int $row, int $highestColumnIndex): array
    {
        $values = [];
        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);
            $value = $cell->getValue();
            $values[$column] = is_scalar($value) || $value === null
                ? (string) $value
                : '';
        }

        return $values;
    }

    private function detectCollectionRow(Worksheet $sheet, int $row, int $highestColumnIndex): ?string
    {
        $collections = [];

        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);
            $value = $cell->getValue();
            if (!is_scalar($value) || $value === null) {
                continue;
            }

            if (preg_match_all('/\$\{([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\}/', (string) $value, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $collections[$match[1]] = true;
                }
            }
        }

        if (count($collections) !== 1) {
            return null;
        }

        return array_key_first($collections);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokensInRow(Worksheet $sheet, int $row, int $highestColumnIndex, array $scalars): void
    {
        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $coordinate = Coordinate::stringFromColumnIndex($column) . $row;
            $cell = $sheet->getCell($coordinate);
            $value = $cell->getValue();

            if (!is_scalar($value) || $value === null) {
                continue;
            }

            $this->writeRendered($cell, (string) $value, $this->replaceScalarTokens((string) $value, $scalars));
        }
    }

    /**
     * A cell that received data through a token is written as text: data
     * that starts with "=" would otherwise become a formula evaluated by
     * the reader's spreadsheet (C2-22). A cell without token is written as
     * the template author wrote it, formulas included.
     */
    private function writeRendered(Cell $cell, string $template, string $rendered): void
    {
        if ($rendered === $template) {
            $cell->setValue($rendered);

            return;
        }

        $cell->setValueExplicit($rendered, DataType::TYPE_STRING);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokens(string $value, array $scalars): string
    {
        return preg_replace_callback(
            '/\$\{([a-zA-Z0-9_]+)\}/',
            static fn(array $matches): string => $scalars[$matches[1]] ?? '',
            $value
        ) ?? $value;
    }

    /**
     * @param array<string,string> $row
     */
    private function replaceCollectionTokens(string $value, string $collectionName, array $row): string
    {
        $pattern = sprintf('/\$\{%s\.([a-zA-Z0-9_]+)\}/', preg_quote($collectionName, '/'));

        return preg_replace_callback(
            $pattern,
            static fn(array $matches): string => $row[$matches[1]] ?? '',
            $value
        ) ?? $value;
    }

    private function copyRowFormatting(Worksheet $sheet, int $sourceRow, int $targetRow, int $highestColumnIndex): void
    {
        $sheet->getRowDimension($targetRow)->setRowHeight(
            $sheet->getRowDimension($sourceRow)->getRowHeight()
        );

        for ($column = 1; $column <= $highestColumnIndex; $column++) {
            $sourceCoordinate = Coordinate::stringFromColumnIndex($column) . $sourceRow;
            $targetCoordinate = Coordinate::stringFromColumnIndex($column) . $targetRow;

            $sheet->duplicateStyle(
                $sheet->getStyle($sourceCoordinate),
                $targetCoordinate
            );
        }
    }

    private function createTempPath(string $extension): string
    {
        $path = $this->files()->temporaryFile('preset-output-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary XLSX file.');
        }

        $target = $path . '.' . $extension;
        if (!@rename($path, $target)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to prepare a temporary XLSX path.');
        }

        return $target;
    }
}
