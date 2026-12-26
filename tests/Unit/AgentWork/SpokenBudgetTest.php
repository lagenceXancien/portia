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

    /** Told to an Agent among other requests, the amount of a colleague's work or of a Routine is not its own. */
    public function testTheAmountOfAnotherWorkIsNotThisOnes(): void
    {
        $budget = new SpokenBudget();
        $asked = 'Rappelle-moi demain ; et confie au Juriste une clause, 300 crédits maximum.';
        self::assertNull($budget->ofThisWork($asked));
        self::assertNull($budget->ofThisWork('Résume ceci. Puis chaque lundi un point, 50 crédits max par passage.'));
        self::assertSame(200.0, $budget->ofThisWork('200 crédits maximum en tout. ' . $asked));
        self::assertSame(300.0, $budget->ofThisWork('Confie ce travail au Juriste, 300 crédits maximum.'));
        self::assertSame(300.0, $budget->read($asked), 'the Chat hands it over with its amount');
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
