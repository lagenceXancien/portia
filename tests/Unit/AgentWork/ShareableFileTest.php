<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionFiles;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessSteps;

/** Recette 08/12: the quote left as « devis.md » and the approval showed { "portia_document_id": … }. */
final class ShareableFileTest extends TestCase
{
    public function testAWrittenDocumentLeavesAsAPdfWithReadableTables(): void
    {
        $text = "# Devis Pâtisserie Kodjo\n\n| N° | Désignation | Total |\n|---|---|---|\n| 4 | Livraison | 30 000 |\n";
        $file = MissionFiles::shareable(['name' => 'devis-kodjo-v2.md', 'mimetype' => 'text/markdown', 'bytes' => $text, 'file_id' => null]);

        self::assertSame(['devis-kodjo-v2.pdf', 'application/pdf'], [$file['name'], $file['mimetype']]);
        self::assertStringStartsWith('%PDF', $file['bytes']);
        self::assertStringContainsString('Livraison', $file['bytes']);
        self::assertStringNotContainsString('|---', $file['bytes']);
        self::assertStringNotContainsString('| 4 |', $file['bytes']);
        // A .md file the Agent deposited is text too.
        $md = MissionFiles::shareable(['name' => 'devis.md', 'mimetype' => 'text/markdown', 'bytes' => $text, 'file_id' => 'f2']);
        self::assertSame(['devis.pdf', 'application/pdf'], [$md['name'], $md['mimetype']]);
        // A real file goes as it is.
        $pdf = ['name' => 'a.pdf', 'mimetype' => 'application/pdf', 'bytes' => '%PDF-1.4', 'file_id' => 'f1'];
        self::assertSame($pdf, MissionFiles::shareable($pdf));
    }

    public function testAnApprovalNamesTheDocumentItSends(): void
    {
        $lines = ProcessSteps::actionDetails(
            ['to_recipients' => 'a@b.test', 'attachment' => '{ "portia_document_id": "01a25673-c3ed-71b7-9e17-981fce0bf327" }'],
            static fn (string $id): ?string => $id === '01a25673-c3ed-71b7-9e17-981fce0bf327' ? 'Devis Kodjo' : null,
        );

        self::assertSame(['to recipients : a@b.test', 'attachment : « Devis Kodjo »'], $lines);
    }
}
