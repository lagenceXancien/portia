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
        $this->expectExceptionMessage($variable . ' must hold neither credentials nor a backslash');

        RealtimeConfigurationGuard::assertSafe(true, $apiUrl, self::KEY, $streamUrl, self::JWT);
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
        // PHP reads one long host name; what takes "\" for "/" reaches the subscribers' address.
        yield 'server API, backslash alone' => [
            'http://app.example.test\\.internal.test:3701/api',
            'https://app.example.test/connection/uni_sse',
            'REALTIME_API_URL',
        ];
    }

    public function testThisMachineUnderTwoOfItsNamesIsStillOneMachine(): void
    {
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://127.0.0.1:3701/api',
            self::KEY,
            'http://localhost.:8000/connection/uni_sse',
            self::JWT,
        );
        self::addToAssertionCount(1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REALTIME_API_URL must be an internal address');

        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://127.0.0.1:8000/api',
            self::KEY,
            'http://localhost:8000/connection/uni_sse',
            self::JWT,
        );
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
        yield 'an address that starts like the loopback' => ['127.0.0.1.example.test'];
    }
}
