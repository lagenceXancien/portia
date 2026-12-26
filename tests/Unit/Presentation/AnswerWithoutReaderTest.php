<?php

declare(strict_types=1);

namespace Presentation\EventStream;

/** PHP's own says nothing under PHPUnit: the reader of these tests leaves when they say so. */
function connection_aborted(): int
{
    return (int) \Tests\Unit\Presentation\AnswerWithoutReaderTest::$hasLeft;
}

namespace Tests\Unit\Presentation;

use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use PHPUnit\Framework\TestCase;
use Presentation\EventStream\Streamer;

/** 25/12: closing the tab threw the answer away; it is now finished and found on coming back. */
final class AnswerWithoutReaderTest extends TestCase
{
    public static bool $hasLeft = false;

    protected function tearDown(): void
    {
        self::$hasLeft = false;
    }

    /** @dataProvider ways */
    public function testAKeptAnswerIsFinishedAndAnotherIsDropped(string $way, array $expected): void
    {
        $written = [];
        ob_start();
        (new class extends Streamer {
            public function open(): void
            {
            }
        })->$way($this->answer($written));
        $sent = (string) ob_get_clean();

        self::assertSame($expected, $written);
        self::assertStringContainsString('un', $sent);
        self::assertStringNotContainsString('trois', $sent, 'nothing is sent to nobody');
    }

    public static function ways(): array
    {
        return [
            'kept in its conversation' => ['streamToTheEnd', ['un', 'deux', 'trois', 'kept']],
            'only for the page' => ['stream', ['un', 'deux', 'cancelled']],
        ];
    }

    /** @param list<string> $written */
    private function answer(array &$written): \Generator
    {
        try {
            foreach (['un', 'deux', 'trois'] as $word) {
                $written[] = $word;
                yield new TextDeltaPart($word);
                self::$hasLeft = true;
            }
            $written[] = 'kept';
        } catch (GenerationCancelledException) {
            $written[] = 'cancelled';
        }
    }
}
