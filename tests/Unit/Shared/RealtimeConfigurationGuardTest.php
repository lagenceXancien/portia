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
    }

    public function testTheSameHostOnAnotherPortIsAnInternalAddress(): void
    {
        RealtimeConfigurationGuard::assertSafe(
            true,
            'http://localhost:3701/api',
            self::KEY,
            'http://localhost:8000/connection/uni_sse',
            self::JWT,
        );

        self::addToAssertionCount(1);
    }
}
