<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use PHPUnit\Framework\TestCase;
use Realtime\Application\ConnectionAttempt;

final class ConnectionAttemptTest extends TestCase
{
    public function testHeadersAreReadWhateverTheirCase(): void
    {
        // As RoadRunner hands them over: lower-cased names, a list of values each.
        $attempt = new ConnectionAttempt([
            'authorization' => ['Bearer abc.DEF-123_~+/='],
            'x-real-ip' => ['203.0.113.9'],
        ]);

        self::assertSame('203.0.113.9', $attempt->header('X-Real-Ip'));
        self::assertSame('abc.DEF-123_~+/=', $attempt->bearerToken());
        self::assertNull($attempt->header('cookie'));
    }

    public function testANameInAnotherCaseIsStillFound(): void
    {
        self::assertSame('ok', (new ConnectionAttempt(['Authorization' => ['Bearer ok']]))->bearerToken());
    }

    /**
     * @dataProvider notTokens
     * @param array<array-key, mixed> $headers
     */
    public function testWhatIsNotAWellFormedBearerTokenIsNoToken(array $headers): void
    {
        self::assertNull((new ConnectionAttempt($headers))->bearerToken());
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function notTokens(): iterable
    {
        yield 'no header' => [[]];
        yield 'no value' => [['authorization' => []]];
        yield 'another scheme' => [['authorization' => ['Basic abc']]];
        yield 'a scheme that only ends like Bearer' => [['authorization' => ['XBearer abc']]];
        yield 'empty token' => [['authorization' => ['Bearer ']]];
        yield 'two tokens' => [['authorization' => ['Bearer abc def']]];
        yield 'line break' => [['authorization' => ["Bearer abc\n"]]];
        yield 'too long' => [['authorization' => ['Bearer ' . str_repeat('a', 513)]]];
        yield 'not text' => [['authorization' => [['Bearer abc']]]];
    }

    public function testOfSeveralValuesOfAHeaderOnlyTheFirstIsRead(): void
    {
        $attempt = new ConnectionAttempt(['authorization' => ['Bearer first', 'Bearer second']]);

        self::assertSame('first', $attempt->bearerToken());
        self::assertNull((new ConnectionAttempt(['authorization' => ['Basic abc', 'Bearer second']]))->bearerToken());
    }

    public function testATokenOf512CharactersIsRead(): void
    {
        $token = str_repeat('a', 512);

        self::assertSame($token, (new ConnectionAttempt(['authorization' => ['Bearer ' . $token]]))->bearerToken());
    }
}
