<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Realtime\Application\Grant;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\Subject;

final class ChannelTest extends TestCase
{
    public function testAChannelIsNamedByItsFamilyAndWhatItIsAbout(): void
    {
        self::assertSame(
            'device:0f8fad5b-d9cb-469f-a165-70867728950e',
            (new Channel(ChannelNamespace::Device, '0f8fad5b-d9cb-469f-a165-70867728950e'))->name(),
        );
        self::assertSame('mission:m_42', (new Channel(ChannelNamespace::Mission, 'm_42'))->name());
    }

    public function testAnIdentifierIsKeptAsWrittenTwoKeysThatDifferByCaseAreTwoThings(): void
    {
        self::assertSame('device:Pc-42_A', (new Channel(ChannelNamespace::Device, 'Pc-42_A'))->name());
        self::assertSame('device:Pc-42_A', (new Subject('device', 'Pc-42_A'))->user());
        self::assertSame('Pc-42_A', (new Grant('Pc-42_A'))->identifier);
    }

    public function testASubscriberIsNamedByItsKindSoTwoKindsNeverCollide(): void
    {
        self::assertSame('device:42', (new Subject('device', '42'))->user());
        self::assertNotSame((new Subject('device', '42'))->user(), (new Subject('session', '42'))->user());
    }

    /** @dataProvider unsafeIdentifiers */
    public function testAChannelRefusesAnIdentifierThatCouldNameSomethingElse(string $identifier): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Channel(ChannelNamespace::Device, $identifier);
    }

    /** @dataProvider unsafeIdentifiers */
    public function testASubscriberRefusesTheSameIdentifiers(string $identifier): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Subject('device', $identifier);
    }

    /** @dataProvider unsafeIdentifiers */
    public function testAGrantRefusesTheSameIdentifiers(string $identifier): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Grant($identifier);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeIdentifiers(): iterable
    {
        yield 'empty' => [''];
        yield 'another family' => ['42:mission'];
        yield 'user boundary of the event server' => ['42#7'];
        yield 'wildcard' => ['*'];
        yield 'space' => ['4 2'];
        yield 'trailing line break' => ["42\n"];
        yield 'too long' => [str_repeat('a', 65)];
    }

    public function testAnIdentifierOf64CharactersIsAccepted(): void
    {
        $identifier = str_repeat('a', 64);

        self::assertSame('user:' . $identifier, (new Channel(ChannelNamespace::User, $identifier))->name());
    }

    /** @dataProvider unsafeKinds */
    public function testAKindOfSubscriberIsAShortLowercaseName(string $kind): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Subject($kind, '42');
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeKinds(): iterable
    {
        yield 'empty' => [''];
        yield 'separator' => ['device:admin'];
        yield 'uppercase' => ['Device'];
        yield 'starts with a digit' => ['1device'];
        yield 'too long' => [str_repeat('a', 33)];
    }
}
