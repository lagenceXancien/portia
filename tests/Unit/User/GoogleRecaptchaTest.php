<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use User\Infrastructure\Services\Captcha\GoogleRecaptcha;
use User\Infrastructure\Services\Captcha\VerificationFailedException;

/**
 * US-104: the captcha answer is checked with the provider, and anything but
 * an explicit success refuses the request. The provider is simulated.
 */
final class GoogleRecaptchaTest extends TestCase
{
    private ?RequestInterface $sent = null;

    public function testTokenAndSecretAreSentToTheProvider(): void
    {
        $this->captcha(new JsonResponse(['success' => true]))->verifyToken('token-of-the-browser');

        self::assertNotNull($this->sent);
        self::assertSame('POST', $this->sent->getMethod());
        self::assertSame('https://www.google.com/recaptcha/api/siteverify', (string) $this->sent->getUri());
        self::assertSame('application/x-www-form-urlencoded', $this->sent->getHeaderLine('Content-Type'));

        parse_str((string) $this->sent->getBody(), $form);
        self::assertSame(['secret' => 'test-only-captcha-secret', 'response' => 'token-of-the-browser'], $form);
    }

    /** @dataProvider refusals */
    public function testAnythingButASuccessIsARefusal(ResponseInterface $response): void
    {
        $this->expectException(Throwable::class);

        $this->captcha($response)->verifyToken('token-of-the-browser');
    }

    /** @return iterable<string, array{ResponseInterface}> */
    public static function refusals(): iterable
    {
        yield 'provider says no' => [new JsonResponse(['success' => false, 'error-codes' => ['invalid-input-response']])];
        yield 'provider error' => [new JsonResponse(['success' => true], 500)];
        yield 'unreadable answer' => [new Response\HtmlResponse('<html>gateway</html>')];
        yield 'answer without verdict' => [new JsonResponse(['hostname' => 'example.test'])];
    }

    public function testRefusalOfTheProviderIsReportedAsAFailedVerification(): void
    {
        $this->expectException(VerificationFailedException::class);

        $this->captcha(new JsonResponse(['success' => false]))->verifyToken('forged');
    }

    public function testUnreachableProviderNeverLetsTheRequestThrough(): void
    {
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('connection refused') extends RuntimeException implements ClientExceptionInterface {
                };
            }
        };

        $this->expectException(ClientExceptionInterface::class);

        (new GoogleRecaptcha($client, new RequestFactory(), 'test-only-captcha-secret'))->verifyToken('token');
    }

    private function captcha(ResponseInterface $response): GoogleRecaptcha
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use ($response) {
            $this->sent = $request;

            return $response;
        });

        return new GoogleRecaptcha($client, new RequestFactory(), 'test-only-captcha-secret');
    }
}
