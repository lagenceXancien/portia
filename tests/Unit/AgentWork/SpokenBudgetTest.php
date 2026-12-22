<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\SpokenBudget;
use PHPUnit\Framework\TestCase;

final class SpokenBudgetTest extends TestCase
{
    /** @dataProvider texts */
    public function testTheLimitAPersonWroteIsReadAndNothingElseIs(string $text, ?float $expected): void
    {
        self::assertSame($expected, (new SpokenBudget())->read($text));
    }

    public static function texts(): array
    {
        return [
            ['Fais un résumé, 2 crédits maximum.', 2.0],
            ['Budget de 300 crédits, pas plus.', 300.0],
            ['budget : 1 500 crédits', 1500.0],
            ['Au plus 2,5 crédits', 2.5],
            ['At most 40 credits, please', 40.0],
            ['30 credits max', 30.0],
            ['Il me reste 300 crédits ce mois-ci', null],
            ['Prépare un budget de 300 000 FCFA', null],
            ['Écris 5 pages maximum', null],
        ];
    }
}
