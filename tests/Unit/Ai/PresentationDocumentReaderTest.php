<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\DocumentReader\Readers\PresentationDocumentReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class PresentationDocumentReaderTest extends TestCase
{
    public function testAPresentationIsReadSlideAfterSlide(): void
    {
        $slide = static fn (string $body): string => '<p:sld xmlns:p="urn:p" xmlns:a="urn:a">' . $body . '</p:sld>';
        $read = $this->read([
            1 => $slide('<a:p><a:r><a:t>Le Fournil </a:t></a:r><a:r><a:t>de Thiès</a:t></a:r></a:p><a:p/>'),
            2 => $slide('<a:p><a:r><a:t>Budget : 4 500 000 FCFA</a:t></a:r></a:p>'),
            3 => '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>' . $slide('<a:p><a:t>&e;</a:t></a:p>'),
        ]);

        self::assertSame("## 1\nLe Fournil de Thiès\n\n## 2\nBudget : 4 500 000 FCFA\n\n## 3", $read);
    }

    /** @param array<int, string> $slides */
    private function read(array $slides): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'slides-');
        try {
            $archive = new ZipArchive();
            $archive->open($path, ZipArchive::OVERWRITE);
            foreach ($slides as $number => $xml) {
                $archive->addFromString("ppt/slides/slide$number.xml", $xml);
            }
            $archive->close();

            return (new PresentationDocumentReader())->read((string) file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
