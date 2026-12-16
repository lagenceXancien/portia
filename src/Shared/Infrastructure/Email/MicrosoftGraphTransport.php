<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Email;

use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointException;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Sends mail through Microsoft 365 (Graph sendMail, HTTPS 443) instead of
 * SMTP. Uses the Graph "service" application and its certificate, which
 * needs the Mail.Send application permission in Entra. The whole MIME
 * message is handed over as is, so HTML, attachments and headers stay
 * exactly what EmailService built.
 */
final class MicrosoftGraphTransport extends AbstractTransport
{
    private ?string $token = null;
    private int $expiresAt = 0;

    public function __construct(
        private HttpClientInterface $http,
        private MicrosoftTokenEndpointInterface $endpoint,
        private GraphClientAssertionProviderInterface $assertions,
        private string $tenantId,
        private string $clientId,
        private string $sender,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($dispatcher, $logger);
    }

    protected function doSend(SentMessage $message): void
    {
        $url = 'https://graph.microsoft.com/v1.0/users/'
            . rawurlencode($this->sender) . '/sendMail';
        $token = $this->token();

        try {
            $response = $this->http->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'text/plain',
                ],
                'body' => base64_encode($message->toString()),
                'timeout' => 10,
                'max_duration' => 30,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
        } catch (Throwable $error) {
            throw new TransportException('Microsoft 365 is unreachable.', 0, $error);
        }

        if ($status !== 202) {
            if ($status === 401) {
                $this->token = null;
            }
            $body = json_decode($response->getContent(false), true);
            $code = is_array($body) ? (string) ($body['error']['code'] ?? '') : '';
            throw new TransportException(sprintf(
                'Microsoft 365 refused the e-mail (HTTP %d%s).',
                $status,
                $code !== '' ? ', ' . $code : '',
            ));
        }
    }

    private function token(): string
    {
        if (
            $this->token !== null
            && $this->expiresAt > time() + 120
        ) {
            return $this->token;
        }

        try {
            $tenant = new MicrosoftTenantId($this->tenantId);
            $client = new MicrosoftClientId($this->clientId);
            $result = $this->endpoint->acquireApplication(
                $tenant,
                $client,
                $this->assertions->assertionFor(
                    GraphAccessMode::SERVICE,
                    $tenant,
                    $client,
                    'https://login.microsoftonline.com/' . $tenant->value . '/oauth2/v2.0/token',
                ),
            );
        } catch (MicrosoftTokenEndpointException $error) {
            throw new TransportException(
                'Microsoft 365 sign-in failed (' . $error->publicCode . ').',
                0,
                $error,
            );
        } catch (Throwable $error) {
            throw new TransportException(
                'Microsoft 365 is not configured: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        $this->token = $result->accessToken;
        $this->expiresAt = $result->expiresAt->getTimestamp();

        return $this->token;
    }

    public function __toString(): string
    {
        return 'microsoft-graph://' . $this->sender;
    }
}
