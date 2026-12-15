<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Editor\ExportEditorDocumentRequestHandler;
use Shared\Infrastructure\Documents\DocxGenerator;
use ZipArchive;

/** Essai 15/12: an Agent's quote downloaded as « devis.md.md », and its table lost in Word. */
final class DocumentExportTest extends TestCase
{
    public function testTheTitleLosesTheExtensionAnAgentGaveIt(): void
    {
        self::assertSame('devis-savonnerie', ExportEditorDocumentRequestHandler::baseName('devis-savonnerie.md'));
        self::assertSame('Point du 15.12', ExportEditorDocumentRequestHandler::baseName('Point du 15.12'));
    }

    public function testAMarkdownTableBecomesAWordTable(): void
    {
        $binary = (new DocxGenerator())->generate('Devis', "# Devis\n\n| Poste | Montant |\n|---|---:|\n| Conseil | 1 000 |\n| Production | 2 000 |\n\n- fin");
        $path = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $binary);
        $zip = new ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        self::assertTrue((new \DOMDocument())->loadXML($xml));
        self::assertSame(1, substr_count($xml, '<w:tbl>'));
        self::assertSame(3, substr_count($xml, '<w:tr>'));
        self::assertStringNotContainsString('---', $xml);
    }
}
