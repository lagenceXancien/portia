<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader\Readers;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\DocumentReaderInterface;
use Override;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Throwable;
use ZipArchive;

/** A workbook as text: the name of each sheet, then its rows, as the person sees them. */
final class SpreadsheetDocumentReader implements DocumentReaderInterface
{
    private const SUPPORTED_IDENTIFIERS = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.spreadsheet',
        'xlsx',
        'ods',
    ];

    /** Bytes a workbook may take once unpacked: a small file can hide a huge one. */
    private const UNPACKED = 100 * 1024 * 1024;

    /** One stray value in the last column would otherwise give each row thousands of empty cells. */
    private const COLUMNS = 100;

    public function __construct(private SafeFileRemover $files = new SafeFileRemover())
    {
    }

    #[Override]
    public function supports(string $identifier): bool
    {
        $mimeType = trim(explode(';', strtolower($identifier))[0]);

        return in_array($mimeType, self::SUPPORTED_IDENTIFIERS, true);
    }

    #[Override]
    public function read(string $contents, ?int $max = null): string
    {
        $path = $this->files->temporaryFile('Spreadsheet');
        file_put_contents($path, $contents);
        $workbook = null;
        try {
            self::assertReasonable($path);
            $workbook = IOFactory::createReaderForFile($path, ['Xlsx', 'Ods'])->load($path);
            $text = '';
            foreach ($workbook->getWorksheetIterator() as $sheet) {
                $text .= self::sheet($sheet, $max === null ? null : $max - mb_strlen($text));
                if ($max !== null && mb_strlen($text) >= $max) {
                    break;
                }
            }

            return $max === null ? $text : mb_substr($text, 0, $max);
        } catch (Throwable $error) {
            throw new UnreadableDocumentException(message: $error->getMessage(), previous: $error);
        } finally {
            $workbook?->disconnectWorksheets();
            $this->files->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    /** The sheet as a table, each value under its column; its empty rows are left out. */
    private static function sheet(Worksheet $sheet, ?int $max): string
    {
        $rows = [];
        $size = 0;
        foreach ($sheet->getRowIterator() as $row) {
            $cells = $row->getCellIterator();
            $cells->setIterateOnlyExistingCells(true);
            $values = [];
            foreach ($cells as $column => $cell) {
                $shown = self::shown($cell);
                $index = Coordinate::columnIndexFromString($column) - 1;
                if ($shown !== '' && $index < self::COLUMNS) {
                    $values[$index] = str_replace(['|', "\n"], ['\|', ' '], $shown);
                }
            }
            if ($values !== []) {
                // Its empty cells keep their place, up to its last value.
                $rows[] = $values + array_fill(0, max(array_keys($values)) + 1, '');
                $size += mb_strlen(implode('', $values)) + 3 * count(end($rows));
            }
            if ($max !== null && $size >= $max) {
                break;
            }
        }
        $width = max([0, ...array_map('count', $rows)]);
        $lines = [];
        foreach ($rows as $values) {
            ksort($values);
            $lines[] = '| ' . implode(' | ', array_pad($values, $width, '')) . ' |';
        }
        // A table is read as one once its first row is set apart from the others.
        array_splice($lines, 1, 0, $rows === [] ? [] : [str_repeat('| --- ', $width) . '|']);

        return '## ' . $sheet->getTitle() . "\n\n" . implode("\n", $lines) . "\n\n";
    }

    /** What the cell shows. A formula keeps the result saved with the file: nothing is computed here. */
    private static function shown(Cell $cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        $format = $cell->getStyle()->getNumberFormat()->getFormatCode();

        return trim((string) NumberFormat::toFormattedString($value ?? '', $format ?? NumberFormat::FORMAT_GENERAL));
    }

    private static function assertReasonable(string $path): void
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableDocumentException('Not a workbook');
        }
        $size = 0;
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $size += (int) ($archive->statIndex($index)['size'] ?? 0);
        }
        $archive->close();
        if ($size > self::UNPACKED) {
            throw new UnreadableDocumentException('Workbook too large');
        }
    }
}
