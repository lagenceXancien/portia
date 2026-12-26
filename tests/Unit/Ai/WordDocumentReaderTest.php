<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\DocumentReader\Readers\WordDocumentReader;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PHPUnit\Framework\TestCase;

final class WordDocumentReaderTest extends TestCase
{
    /** On one line, the rows of an invoice could not be told apart (25/12). */
    public function testAWordFileKeepsItsHeadingsAndItsTables(): void
    {
        $word = new PhpWord();
        $word->addTitleStyle(1, ['bold' => true]);
        $section = $word->addSection();
        $section->addTitle('Accueil', 1);
        $table = $section->addTable();
        $table->addRow();
        $table->addCell()->addText('Procédure');
        $table->addCell()->addText('Activer le compte');
        $table->addRow();
        $table->addCell()->addText('Vérification');
        $table->addCell()->addText('Confirmer les accès');
        $path = tempnam(sys_get_temp_dir(), 'word-reader-');
        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);
            $reader = new WordDocumentReader();
            $text = $reader->read(file_get_contents($path));
            self::assertStringStartsWith("# Accueil\n\n", $text);
            self::assertStringContainsString("| Procédure | Activer le compte |\n| Vérification | Confirmer les accès |", $text);
            self::assertSame('# Accueil', $reader->read(file_get_contents($path), 9));
        } finally {
            unlink($path);
        }
    }
}
