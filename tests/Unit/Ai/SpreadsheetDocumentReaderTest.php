<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Ai\Infrastructure\Services\DocumentReader\Readers\SpreadsheetDocumentReader;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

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

    /** « 250,000 » reads as 250 in French (real trial of 30/12): shown, amounts follow the person's language. */
    public function testShownToAPersonAmountsFollowTheirLanguage(): void
    {
        $workbook = new Spreadsheet();
        $sheet = $workbook->getActiveSheet()->setTitle('Budget');
        $sheet->fromArray([['Impression, v1.2', 250000, 1234.5, 0.125, 46365, 2.5]]);
        foreach (['B1' => '#,##0', 'C1' => '#,##0.00', 'D1' => '0.0%', 'E1' => 'dd/mm/yyyy'] as $cell => $format) {
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
        }
        ob_start();
        (new Xlsx($workbook))->save('php://output');
        $bytes = (string) ob_get_clean();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(static fn (string $reader): object => new $reader());
        $fetcher = (new \ReflectionClass(PublicHttpFetcher::class))->newInstanceWithoutConstructor();
        $reader = new DocumentReader($fetcher, $container);

        $french = $reader->words($bytes, 'xlsx', 6000, 'fr-FR');
        self::assertMatchesRegularExpression(
            '~\| Impression, v1\.2 \| 250\h000 \| 1\h234,50 \| 12,5% \| 09/12/2026 \| 2,5 \|~u',
            $french,
        );
        $english = '| Impression, v1.2 | 250,000 | 1,234.50 | 12.5% | 09/12/2026 | 2.5 |';
        self::assertStringContainsString($english, $reader->words($bytes, 'xlsx', 6000, 'en-US'));
        // What an AI reads does not depend on who opened a file before.
        self::assertStringContainsString($english, (string) $reader->read($bytes, 'xlsx'));
    }
}
