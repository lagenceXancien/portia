<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Services\ProcessSteps;

/** Essai 15/12: « Montant HT : 16000000 » read as a code in an approval's facts. */
final class ProcessFactsTest extends TestCase
{
    public function testLargeNumbersAreGroupedAndYearsOrCodesStayAsTyped(): void
    {
        $facts = (new \ReflectionMethod(ProcessSteps::class, 'answerFacts'))->invoke(null, [
            ['label' => 'Montant HT', 'value' => '16000000'],
            ['label' => 'Marge nette', 'value' => '43.0'],
            ['label' => 'Taux', 'value' => '33.25'],
            ['label' => 'Code', 'value' => '012'],
            ['label' => 'Année', 'value' => '2026'],
            ['label' => 'Total', 'value' => '1234567.50'],
        ], 'Dossier');

        self::assertSame([
            "Montant HT : 16\u{202F}000\u{202F}000",
            'Marge nette : 43',
            'Taux : 33.25',
            'Code : 012',
            'Année : 2026',
            "Total : 1\u{202F}234\u{202F}567.5",
        ], $facts);
    }
}
