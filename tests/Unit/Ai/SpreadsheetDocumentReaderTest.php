<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\Readers\SpreadsheetDocumentReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/** An Excel file is read as the person sees it: sheets, dates, amounts, results of formulas (25/12). */
final class SpreadsheetDocumentReaderTest extends TestCase
{
    public function testAWorkbookIsReadAsItIsSeen(): void
    {
        $workbook = new Spreadsheet();
        $sales = $workbook->getActiveSheet()->setTitle('Ventes');
        $sales->fromArray([['Jour', 'Pain', 'Total'], [46365, 1200, null], [46366, null, 800]]);
        $sales->getStyle('A2:A3')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $sales->setCellValue('C2', '=B2+C3');
        $workbook->createSheet()->setTitle('Notes')->setCellValue('B4', 'Fermé le 25');
        ob_start();
        (new Xlsx($workbook))->save('php://output');
        $bytes = (string) ob_get_clean();
        $reader = new SpreadsheetDocumentReader();

        $text = $reader->read($bytes);
        self::assertStringContainsString("## Ventes\n\n| Jour | Pain | Total |\n| --- | --- | --- |\n", $text);
        self::assertStringContainsString('| 09/12/2026 | 1200 | 2000 |', $text);
        // An empty cell keeps its place, so that each value stays under its column.
        self::assertStringContainsString("| 10/12/2026 |  | 800 |\n", $text);
        self::assertStringContainsString("## Notes\n", $text);
        self::assertStringContainsString('Fermé le 25', $text);
        self::assertSame(9, mb_strlen($reader->read($bytes, 9)));
        self::assertTrue($reader->supports('XLSX'));

        $this->expectException(UnreadableDocumentException::class);
        $reader->read('not a workbook');
    }
}
