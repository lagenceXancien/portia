<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;

/**
 * US-072: a signed file URL opens one file, for a limited time.
 */
final class StoredFileUrlSignerTest extends TestCase
{
    private const PATH = 'workspace/user/0b9d4c1e.png';

    public function testSignedQueryIsAcceptedUntilItExpires(): void
    {
        $signer = new StoredFileUrlSigner($this->fixture());
        $now = new DateTimeImmutable('2026-10-01T10:00:00+00:00');
        $query = $this->query($signer->query(self::PATH, 300, $now));

        self::assertTrue($signer->accepts(self::PATH, $query, $now));
        self::assertTrue($signer->accepts(self::PATH, $query, $now->modify('+300 seconds')));
        self::assertFalse($signer->accepts(self::PATH, $query, $now->modify('+301 seconds')));
    }

    public function testLeadingSlashDoesNotChangeTheFile(): void
    {
        $signer = new StoredFileUrlSigner($this->fixture());
        $now = new DateTimeImmutable('2026-10-01T10:00:00+00:00');

        self::assertTrue($signer->accepts(
            '/' . self::PATH,
            $this->query($signer->query(self::PATH, 300, $now)),
            $now,
        ));
    }

    /** @dataProvider refusedQueries */
    public function testTamperedOrIncompleteQueryIsRefused(callable $tamper): void
    {
        $signer = new StoredFileUrlSigner($this->fixture());
        $now = new DateTimeImmutable('2026-10-01T10:00:00+00:00');
        $query = $tamper($this->query($signer->query(self::PATH, 300, $now)));

        self::assertFalse($signer->accepts(self::PATH, $query, $now));
    }

    public function testSignatureOfAnotherFileIsRefused(): void
    {
        $signer = new StoredFileUrlSigner($this->fixture());
        $now = new DateTimeImmutable('2026-10-01T10:00:00+00:00');

        self::assertFalse($signer->accepts(
            'workspace/user/another.png',
            $this->query($signer->query(self::PATH, 300, $now)),
            $now,
        ));
    }

    public function testSignatureOfAnotherKeyIsRefused(): void
    {
        $now = new DateTimeImmutable('2026-10-01T10:00:00+00:00');
        $query = $this->query((new StoredFileUrlSigner($this->fixture()))->query(self::PATH, 300, $now));

        self::assertFalse(
            (new StoredFileUrlSigner(str_repeat('another-fixture-', 3)))->accepts(self::PATH, $query, $now),
        );
    }

    public function testShortKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StoredFileUrlSigner('short');
    }

    /** @return iterable<string, array{callable}> */
    public static function refusedQueries(): iterable
    {
        yield 'no signature' => [static fn (array $query): array => ['expires' => $query['expires']]];
        yield 'no expiry' => [static fn (array $query): array => ['signature' => $query['signature']]];
        yield 'empty' => [static fn (array $query): array => []];
        yield 'expiry extended' => [
            static fn (array $query): array => ['expires' => (string) ($query['expires'] + 3600)] + $query,
        ];
        yield 'signature altered' => [
            static fn (array $query): array => ['signature' => strrev($query['signature'])] + $query,
        ];
        yield 'expiry not a number' => [static fn (array $query): array => ['expires' => 'never'] + $query];
        yield 'values sent as arrays' => [
            static fn (array $query): array => ['expires' => [$query['expires']], 'signature' => [$query['signature']]],
        ];
    }

    /** Test value only: it signs nothing outside this test. */
    private function fixture(): string
    {
        return str_repeat('test-only-', 4);
    }

    /** @return array<string, string> */
    private function query(string $query): array
    {
        parse_str($query, $values);

        return $values;
    }
}
