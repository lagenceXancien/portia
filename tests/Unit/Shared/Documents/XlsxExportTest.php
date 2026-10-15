<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\XlsxOutputTemplateRenderer;
use Shared\Infrastructure\Documents\XlsxGenerator;

/**
 * C2-22: the spreadsheet export is exercised end to end, the produced file
 * being read back with PhpSpreadsheet 5. Neither XlsxGenerator nor
 * XlsxOutputTemplateRenderer had a test after the PhpSpreadsheet upgrade.
 */
final class XlsxExportTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testTheGeneratorProducesAWorkbookThatReadsBack(): void
    {
        $bytes = (new XlsxGenerator())->generate('Ventes 2026', '', [
            [
                'name' => 'Trimestre 1',
                'rows' => [['Produit', 'Quantité', 'Actif'], ['Abonnement', 12, true], ['Crédits', 3.5, false]],
            ],
            ['name' => 'Notes', 'rows' => [['=SUM(A1:A2)'], ['']]],
        ]);

        $workbook = $this->load($bytes);

        self::assertSame(['Trimestre 1', 'Notes'], $workbook->getSheetNames());
        $first = $workbook->getSheetByName('Trimestre 1');
        self::assertSame('Produit', $first->getCell('A1')->getFormattedValue());
        self::assertSame(12, $first->getCell('B2')->getValue());
        self::assertSame(3.5, $first->getCell('B3')->getValue());
        self::assertTrue($first->getCell('C2')->getValue());
        self::assertFalse($first->getCell('C3')->getValue());
        $notes = $workbook->getSheetByName('Notes');
        self::assertNotSame(DataType::TYPE_FORMULA, $notes->getCell('A1')->getDataType(), 'text, not a formula');
        self::assertSame('=SUM(A1:A2)', $notes->getCell('A1')->getFormattedValue());
    }

    /**
     * Before this correction every textual export crashed: a literal was
     * passed by reference to the sheet naming helper.
     *
     * @dataProvider textualContents
     */
    public function testTheGeneratorAcceptsTheTextualShapes(string $content): void
    {
        $bytes = (new XlsxGenerator())->generate('Export', $content);

        $sheet = $this->load($bytes)->getActiveSheet();

        self::assertSame('Export', $sheet->getTitle());
        self::assertSame('Nom', $sheet->getCell('A1')->getFormattedValue());
        self::assertSame('Total', $sheet->getCell('B1')->getFormattedValue());
        self::assertSame('Alpha', $sheet->getCell('A2')->getFormattedValue());
        self::assertSame(10, $sheet->getCell('B2')->getValue());
    }

    /** @return iterable<string, array{string}> */
    public static function textualContents(): iterable
    {
        yield 'json list' => ['[["Nom","Total"],["Alpha",10]]'];
        yield 'fenced csv' => ["```csv\nNom,Total\nAlpha,10\n```"];
        yield 'tab separated' => ["Nom\tTotal\nAlpha\t10"];
    }

    public function testTheGeneratorRefusesAnEmptyExport(): void
    {
        $this->expectExceptionMessage('Missing spreadsheet content.');

        (new XlsxGenerator())->generate('Vide', '   ');
    }

    public function testTheTemplateRendererFillsScalarsAndRepeatsCollectionRows(): void
    {
        $template = new Spreadsheet();
        $sheet = $template->getActiveSheet();
        $sheet->setCellValue('A1', 'Client : ${client_name}');
        $sheet->setCellValue('A2', '${line_items.description}');
        $sheet->setCellValue('B2', '${line_items.qty}');
        $sheet->setCellValue('A3', '=SUM(B2:B2)');
        $sheet->setCellValue('A4', 'Total ${currency}');

        $result = (new XlsxOutputTemplateRenderer())->render(
            $this->bytesOf($template),
            'Devis',
            ['client_name' => 'Acme & Partners', 'currency' => 'EUR'],
            ['line_items' => [
                ['description' => 'Audit', 'qty' => '2'],
                ['description' => '=HYPERLINK("https://evil.example")', 'qty' => '1'],
                ['description' => 'Stratégie', 'qty' => '3'],
            ]],
        );

        self::assertSame('Devis.xlsx', $result->getFilename());
        $output = $this->load($result->getContent())->getActiveSheet();
        self::assertSame('Client : Acme & Partners', $output->getCell('A1')->getFormattedValue());
        self::assertSame('Audit', $output->getCell('A2')->getFormattedValue());
        self::assertSame('2', $output->getCell('B2')->getFormattedValue());
        self::assertSame('=HYPERLINK("https://evil.example")', $output->getCell('A3')->getFormattedValue());
        self::assertSame(DataType::TYPE_STRING, $output->getCell('A3')->getDataType(), 'injected data stays text');
        self::assertSame('Stratégie', $output->getCell('A4')->getFormattedValue());
        self::assertSame('=SUM(B2:B2)', $output->getCell('A5')->getValue(), 'the template formula moved down');
        self::assertSame(DataType::TYPE_FORMULA, $output->getCell('A5')->getDataType(), 'the author formula stays one');
        self::assertSame('Total EUR', $output->getCell('A6')->getFormattedValue());
    }

    private function bytesOf(Spreadsheet $spreadsheet): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx-template-');
        $this->files[] = (string) $path;
        (new XlsxWriter($spreadsheet))->save((string) $path);

        return (string) file_get_contents((string) $path);
    }

    private function load(string $bytes): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx-output-');
        $this->files[] = (string) $path;
        file_put_contents((string) $path, $bytes);

        return IOFactory::load((string) $path);
    }
}
