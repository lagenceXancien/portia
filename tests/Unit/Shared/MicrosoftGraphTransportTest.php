<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use DateTimeImmutable;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Graph\MicrosoftTokenResult;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Email\MicrosoftGraphTransport;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

final class MicrosoftGraphTransportTest extends TestCase
{
    private const TENANT = '11111111-1111-1111-1111-111111111111';
    private const CLIENT = '22222222-2222-2222-2222-222222222222';

    public function testSendsTheMimeMessageToGraphWithOneTokenForTwoMails(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls) {
            $calls[] = compact('method', 'url', 'options');
            return new MockResponse('', ['http_code' => 202]);
        });
        $endpoint = $this->endpoint();
        $transport = $this->transport($http, $endpoint);

        $transport->send($this->email('Hello'));
        $transport->send($this->email('Again'));

        self::assertSame(1, $endpoint->calls, 'the token is reused while valid');
        self::assertCount(2, $calls);
        self::assertSame('POST', $calls[0]['method']);
        self::assertSame(
            'https://graph.microsoft.com/v1.0/users/noreply%40example.com/sendMail',
            $calls[0]['url'],
        );
        self::assertContains('Authorization: Bearer token-1', $calls[0]['options']['headers']);
        $mime = base64_decode($calls[0]['options']['body'], true);
        self::assertIsString($mime);
        self::assertStringContainsString('Subject: Hello', $mime);
        self::assertStringContainsString('To: someone@example.org', $mime);
    }

    public function testARefusalFromGraphFailsTheSend(): void
    {
        $http = new MockHttpClient(new MockResponse(
            '{"error":{"code":"ErrorAccessDenied"}}',
            ['http_code' => 403],
        ));
        $transport = $this->transport($http, $this->endpoint());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('HTTP 403, ErrorAccessDenied');
        $transport->send($this->email('Hello'));
    }

    private function transport(MockHttpClient $http, MicrosoftTokenEndpointInterface $endpoint): MicrosoftGraphTransport
    {
        $assertions = $this->createStub(GraphClientAssertionProviderInterface::class);
        $assertions->method('assertionFor')->willReturn('signed-assertion');

        return new MicrosoftGraphTransport(
            $http,
            $endpoint,
            $assertions,
            self::TENANT,
            self::CLIENT,
            'noreply@example.com',
        );
    }

    private function endpoint(): CountingTokenEndpoint
    {
        return new CountingTokenEndpoint();
    }

    private function email(string $subject): Email
    {
        return (new Email())
            ->from('noreply@example.com')
            ->to('someone@example.org')
            ->subject($subject)
            ->text('Body');
    }
}

final class CountingTokenEndpoint implements MicrosoftTokenEndpointInterface
{
    public int $calls = 0;

    public function exchangeDelegatedCode(...$args): MicrosoftTokenResult
    {
        throw new \LogicException();
    }

    public function refreshDelegated(...$args): MicrosoftTokenResult
    {
        throw new \LogicException();
    }

    public function acquireApplication(...$args): MicrosoftTokenResult
    {
        $this->calls++;

        return new MicrosoftTokenResult(
            'token-' . $this->calls,
            null,
            new DateTimeImmutable('+1 hour'),
            [],
        );
    }
}
