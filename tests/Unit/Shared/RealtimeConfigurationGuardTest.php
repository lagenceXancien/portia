<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\RealtimeConfigurationGuard;

final class RealtimeConfigurationGuardTest extends TestCase
{
    private const KEY = 'k3y-0123456789-0123456789-012345';
    private const JWT = 'jwt-0123456789-0123456789-0123456789';
    private const API = 'http://127.0.0.1:3701/api';
    private const STREAM = 'https://app.example.test/connection/uni_sse';

    public function testNothingIsRequiredWhileTheEventServerIsOff(): void
    {
        RealtimeConfigurationGuard::assertSafe(false, '', '', '', '');

        self::addToAssertionCount(1);
    }

    public function testACompleteConfigurationStarts(): void
    {
        RealtimeConfigurationGuard::assertSafe(true, self::API, self::KEY, self::STREAM, self::JWT);
        // Docker: the server API is reached by its service name.
        RealtimeConfigurationGuard::assertSafe(true, 'http://centrifugo:3701/api', self::KEY, self::STREAM, self::JWT);
        // A developer's machine has no certificate.
        RealtimeConfigurationGuard::assertSafe(
            true,
            self::API,
            self::KEY,
            'http://localhost:8000/connection/uni_sse',
            self::JWT,
        );

        self::addToAssertionCount(3);
    }

    public function testAKeyOf31BytesIsRefusedAndOneOf32Starts(): void
    {
        RealtimeConfigurationGuard::assertSafe(true, self::API, str_repeat('a', 32), self::STREAM, self::JWT);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_KEY must hold at least 32 bytes');

        RealtimeConfigurationGuard::assertSafe(true, self::API, str_repeat('a', 31), self::STREAM, self::JWT);
    }

    public function testTheKeyOfTheSessionsIsNotReused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_KEY must not reuse JWT_TOKEN');

        RealtimeConfigurationGuard::assertSafe(true, self::API, self::JWT, self::STREAM, self::JWT);
    }

    public function testSubscribersNeverConnectWithoutEncryption(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_STREAM_URL must use https');

        RealtimeConfigurationGuard::assertSafe(
            true,
            self::API,
            self::KEY,
            'http://app.example.test/connection/uni_sse',
            self::JWT,
        );
    }

    /** @dataProvider notUrls */
    public function testAnAddressThatIsNotAnHttpUrlIsRefused(string $apiUrl, string $streamUrl, string $variable): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($variable . ' must be an http(s) URL');

        RealtimeConfigurationGuard::assertSafe(true, $apiUrl, self::KEY, $streamUrl, self::JWT);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function notUrls(): iterable
    {
        yield 'no public address' => [self::API, '', 'REALTIME_STREAM_URL'];
        yield 'public address without a scheme' => [self::API, 'app.example.test/connection', 'REALTIME_STREAM_URL'];
        yield 'websocket scheme' => [self::API, 'wss://app.example.test/connection', 'REALTIME_STREAM_URL'];
        yield 'no server API' => ['', self::STREAM, 'REALTIME_API_URL'];
        yield 'server API on another protocol' => ['grpc://127.0.0.1:3701', self::STREAM, 'REALTIME_API_URL'];
        // What opens the address reads port 0 as the port of the scheme: here 80, where subscribers connect.
        yield 'server API on port 0' => [
            'http://127.0.0.1:0/api',
            'http://localhost/connection/uni_sse',
            'REALTIME_API_URL',
        ];
        yield 'server API on port 0, written twice' => [
            'http://127.0.0.1:00/api',
            'http://localhost:80/connection/uni_sse',
            'REALTIME_API_URL',
        ];
        yield 'public address on port 0' => [
            self::API,
            'https://app.example.test:0/connection/uni_sse',
            'REALTIME_STREAM_URL',
        ];
        // PHP reads another host, app.example.test_ ; others drop the character and reach the subscribers' one.
        yield 'server API, a tab after the host' => [
            "http://app.example.test\t:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, a line break after the host' => [
            "http://app.example.test\n:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, a null byte after the host' => [
            "http://app.example.test\0:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, a delete character after the host' => [
            "http://app.example.test\x7f:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, a space in the host' => [
            'http://app.example.test :3701/api',
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'public address, a tab in the host' => [
            self::API,
            "https://app.example.test\t.elsewhere.test/connection/uni_sse",
            'REALTIME_STREAM_URL',
        ];
        yield 'server API, a carriage return after the host' => [
            "http://app.example.test\r:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, the first control character' => [
            "http://app.example.test\x01:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, the last control character' => [
            "http://app.example.test\x1f:3701/api",
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, a space in the path' => ['http://127.0.0.1:3701/a pi', self::STREAM, 'REALTIME_API_URL'];
        yield 'public address, a tab in the path' => [
            self::API,
            "https://app.example.test/connection/uni\t_sse",
            'REALTIME_STREAM_URL',
        ];
    }

    /** @dataProvider apiUrlsThatDoNotEndWithTheirPath */
    public function testTheServerApiAddressEndsWithItsPathSinceTheMethodIsAddedAfterIt(
        string $apiUrl,
        string $streamUrl = self::STREAM,
    ): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'REALTIME_API_URL must end with its path, without a query, a fragment or a backslash',
        );

        RealtimeConfigurationGuard::assertSafe(true, $apiUrl, self::KEY, $streamUrl, self::JWT);
    }

    /** @return iterable<string, list<string>> */
    public static function apiUrlsThatDoNotEndWithTheirPath(): iterable
    {
        yield 'a query' => ['http://127.0.0.1:3701/api?x=1'];
        yield 'a fragment' => ['http://127.0.0.1:3701/api#frag'];
        yield 'a query that looks like credentials' => ['http://127.0.0.1:3701?@app.example.test/api'];
        yield 'a fragment that looks like credentials' => ['http://127.0.0.1:3701#@app.example.test/api'];
        yield 'an empty query' => ['http://127.0.0.1:3701/api?'];
        yield 'an empty fragment' => ['http://127.0.0.1:3701/api#'];
        yield 'a backslash in the path' => ['http://127.0.0.1:3701/api\\x'];
        yield "a query, on a developer's machine" => [
            'http://centrifugo:3701/api?x=1',
            'http://localhost:8000/connection/uni_sse',
        ];
    }

    public function testThePublicAddressMayCarryAQuery(): void
    {
        $this->expectNotToPerformAssertions();

        RealtimeConfigurationGuard::assertSafe(
            true,
            self::API,
            self::KEY,
            'https://app.example.test/connection/uni_sse?region=eu',
            self::JWT,
        );
    }

    public function testASchemeIsReadWhateverItsCase(): void
    {
        RealtimeConfigurationGuard::assertSafe(
            true,
            'HTTP://127.0.0.1:3701/api',
            self::KEY,
            'HTTPS://app.example.test/connection/uni_sse',
            self::JWT,
        );
        self::addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        // Port 443 is the port of HTTPS however it is written.
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://127.0.0.1:443/api',
            self::KEY,
            'HTTPS://localhost/connection/uni_sse',
            self::JWT,
        );
    }

    /** @dataProvider publicApiUrls */
    public function testTheServerApiIsNeverTheAddressSubscribersUse(string $apiUrl): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(true, $apiUrl, self::KEY, self::STREAM, self::JWT);
    }

    /** @return iterable<string, array{string}> */
    public static function publicApiUrls(): iterable
    {
        yield 'same origin' => ['https://app.example.test/api'];
        yield 'same origin, port written' => ['https://app.example.test:443/api'];
        yield 'same origin, other case' => ['https://APP.example.test/api'];
        // The key would travel in clear to the public interface.
        yield 'same public host, another port' => ['http://app.example.test:3701/api'];
        yield 'same public host, another port, encrypted' => ['https://app.example.test:3701/api'];
        yield 'same public host, written with its final dot' => ['http://app.example.test.:3701/api'];
        yield 'same public host, written with two final dots' => ['http://app.example.test..:3701/api'];
    }

    public function testAPublicNameThatLooksLikeThisMachineIsNotReachedOnAnotherPortEither(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://localhost.example.test:3701/api',
            self::KEY,
            'https://localhost.example.test/connection/uni_sse',
            self::JWT,
        );
    }

    /** @dataProvider addressesNotReadTheSameWayByEveryone */
    public function testAnAddressWhoseHostDependsOnWhoReadsItIsRefused(
        string $apiUrl,
        string $streamUrl,
        string $variable,
    ): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($variable . ' must name its host plainly, without credentials');

        RealtimeConfigurationGuard::assertSafe(true, $apiUrl, self::KEY, $streamUrl, self::JWT);
    }

    /**
     * What opens the address decodes it and folds its letters before looking the name up: each of
     * these reaches app.example.test, the subscribers' address.
     *
     * @dataProvider subscribersHostInDisguise
     */
    public function testTheSubscribersHostWrittenAnotherWayIsNotAnInternalAddress(string $host): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must name its host plainly');

        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://' . $host . ':3701/api',
            self::KEY,
            'https://app.example.test/connection/uni_sse',
            self::JWT,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function subscribersHostInDisguise(): iterable
    {
        yield 'encoded dot' => ['app%2eexample.test'];
        yield 'encoded final dot' => ['app.example.test%2e'];
        yield 'full-width letter' => ["\u{FF41}pp.example.test"];
        yield 'ideographic full stop' => ["app\u{3002}example.test"];
        yield 'soft hyphen, invisible' => ["app\u{00AD}.example.test"];
    }

    /** @dataProvider internalAddresses */
    public function testAnInternalNameOrAddressIsAccepted(string $apiUrl): void
    {
        $this->expectNotToPerformAssertions();

        RealtimeConfigurationGuard::assertSafe(
            true,
            $apiUrl,
            self::KEY,
            'https://app.example.test/connection/uni_sse',
            self::JWT,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function internalAddresses(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:3701/api'];
        yield 'loopback, IPv6' => ['http://[::1]:3701/api'];
        yield 'a Compose service' => ['http://centrifugo:3701/api'];
        yield 'a Compose service with an underscore and a hyphen' => ['http://portia_centrifugo-1:3701/api'];
        yield 'a private address' => ['https://10.0.0.12:3701/api'];
        yield 'a private address, IPv4 written inside IPv6' => ['http://[::ffff:10.0.0.12]:3701/api'];
        yield 'an internal name, upper case' => ['http://Events.Internal.Test:3701/api'];
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addressesNotReadTheSameWayByEveryone(): iterable
    {
        // PHP reads localhost; a browser reads elsewhere.test, without encryption.
        yield 'stream, backslash before the at sign' => [
            self::API,
            'http://elsewhere.test\\@localhost/connection/uni_sse',
            'REALTIME_STREAM_URL',
        ];
        yield 'stream, backslash alone' => [
            self::API,
            'https://app.example.test\\.elsewhere.test/connection/uni_sse',
            'REALTIME_STREAM_URL',
        ];
        yield 'stream, credentials' => [
            self::API,
            'https://someone@app.example.test/connection/uni_sse',
            'REALTIME_STREAM_URL',
        ];
        yield 'server API, backslash before the at sign' => [
            'http://app.example.test\\@127.0.0.1:3701/api',
            self::STREAM,
            'REALTIME_API_URL',
        ];
        yield 'server API, credentials' => ['http://someone@127.0.0.1:3701/api', self::STREAM, 'REALTIME_API_URL'];
        yield 'server API, empty credentials' => ['http://@127.0.0.1:3701/api', self::STREAM, 'REALTIME_API_URL'];
        // The part after "%" names a network card: not every reader keeps it.
        yield 'server API, IPv6 with a zone' => ['http://[fe80::1%eth0]:3701/api', self::STREAM, 'REALTIME_API_URL'];
        yield 'server API, backslash after the port' => [
            'http://127.0.0.1:3701\\@app.example.test/api',
            self::STREAM,
            'REALTIME_API_URL',
        ];
        // PHP reads one long host name; what takes "\" for "/" reaches the subscribers' address.
        yield 'server API, backslash alone' => [
            'http://app.example.test\\.internal.test:3701/api',
            'https://app.example.test/connection/uni_sse',
            'REALTIME_API_URL',
        ];
    }

    /** @dataProvider twoNamesOfThisMachine */
    public function testThisMachineUnderTwoOfItsNamesIsStillOneMachine(string $api, string $stream): void
    {
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://' . $api . ':3701/api',
            self::KEY,
            'http://' . $stream . '.:8000/connection/uni_sse',
            self::JWT,
        );
        self::addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://' . $api . ':8000/api',
            self::KEY,
            'http://' . $stream . ':8000/connection/uni_sse',
            self::JWT,
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function twoNamesOfThisMachine(): iterable
    {
        yield 'IPv4 and the name' => ['127.0.0.1', 'localhost'];
        yield 'IPv6 and the name' => ['[::1]', 'localhost'];
        yield 'the name and IPv4' => ['localhost', '127.0.0.1'];
    }

    /** @dataProvider portsLeftUnwritten */
    public function testAPortLeftUnwrittenIsThePortOfItsScheme(string $streamUrl, string $samePort): void
    {
        // A higher port than the subscribers' is another port all the same.
        RealtimeConfigurationGuard::assertSafe(true, self::API, self::KEY, $streamUrl, self::JWT);
        self::addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(true, $samePort, self::KEY, $streamUrl, self::JWT);
    }

    /** @return iterable<string, array{string, string}> */
    public static function portsLeftUnwritten(): iterable
    {
        yield 'http is 80' => ['http://localhost/connection/uni_sse', 'http://127.0.0.1:80/api'];
        yield 'https is 443' => ['https://localhost/connection/uni_sse', 'http://127.0.0.1:443/api'];
        yield 'unwritten on the API side' => ['http://localhost:80/connection/uni_sse', 'http://127.0.0.1/api'];
    }

    /** @dataProvider developerMachines */
    public function testOnADevelopersMachineTheServerApiIsTheSameHostOnAnotherPort(string $host): void
    {
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://' . $host . ':3701/api',
            self::KEY,
            'http://' . $host . ':8000/connection/uni_sse',
            self::JWT,
        );
        self::addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://' . $host . ':8000/api',
            self::KEY,
            'http://' . $host . ':8000/connection/uni_sse',
            self::JWT,
        );
    }

    public function testOnADevelopersMachineAnotherMachineMayListenOnTheSubscribersPort(): void
    {
        $this->expectNotToPerformAssertions();

        // Docker: the service named centrifugo is not this machine, whatever its port.
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://centrifugo:8000/api',
            self::KEY,
            'http://localhost:8000/connection/uni_sse',
            self::JWT,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function developerMachines(): iterable
    {
        yield 'by name' => ['localhost'];
        yield 'IPv4' => ['127.0.0.1'];
        yield 'IPv6' => ['[::1]'];
    }

    /** @dataProvider namesThatOnlyLookLocal */
    public function testAPublicNameThatLooksLikeThisMachineStillNeedsEncryption(string $host): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_STREAM_URL must use https');

        RealtimeConfigurationGuard::assertSafe(
            true,
            self::API,
            self::KEY,
            'http://' . $host . '/connection/uni_sse',
            self::JWT,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function namesThatOnlyLookLocal(): iterable
    {
        yield 'localhost as a subdomain' => ['localhost.example.test'];
        yield 'localhost as a suffix' => ['notlocalhost'];
        yield 'a name under localhost' => ['app.localhost'];
        yield 'an address that starts like the loopback' => ['127.0.0.1.example.test'];
        yield 'every interface of this machine at once' => ['0.0.0.0'];
    }
}
