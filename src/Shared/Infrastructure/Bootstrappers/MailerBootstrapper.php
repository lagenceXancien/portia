<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Easy\Container\Attributes\Inject;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Email\MicrosoftGraphTransport;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class MailerBootstrapper implements BootstrapperInterface
{
    /**
     * @param Application $app 
     * @param EventDispatcherInterface $dispatcher 
     * @param LoggerInterface $logger 
     * @param array $mail 
     * @param array $smtp 
     * @return void 
     */
    public function __construct(
        private Application $app,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
        private HttpClientInterface $http,
        private MicrosoftTokenEndpointInterface $tokenEndpoint,
        private GraphClientAssertionProviderInterface $graphAssertions,

        #[Inject('option.mail')]
        private array $mail = [],

        #[Inject('option.smtp')]
        private array $smtp = [],

        #[Inject('option.microsoft.graph.service.client_id')]
        private ?string $microsoftClientId = null,
    ) {}

    /** @return void  */
    public function bootstrap(): void
    {
        switch ($this->mail['transport'] ?? null) {
            case 'smtp':
                $transport = new EsmtpTransport(
                    $this->smtp['host'] ?? 'localhost',
                    (int)($this->smtp['port'] ?? 0),
                    dispatcher: $this->dispatcher
                );

                if (isset($this->smtp['username'])) {
                    $transport->setUsername($this->smtp['username']);
                }

                if (isset($this->smtp['password'])) {
                    $transport->setPassword($this->smtp['password']);
                }

                break;

            case 'microsoft':
                $transport = new MicrosoftGraphTransport(
                    $this->http,
                    $this->tokenEndpoint,
                    $this->graphAssertions,
                    trim((string) ($this->mail['microsoft']['tenant_id'] ?? '')),
                    trim((string) $this->microsoftClientId),
                    trim((string) ($this->mail['from']['address'] ?? '')),
                    $this->dispatcher,
                    $this->logger,
                );
                break;

            default:
                $transport = new NullTransport(
                    dispatcher: $this->dispatcher,
                    logger: $this->logger,
                );
                break;
        }

        $mailer = new Mailer($transport, null, $this->dispatcher);
        $this->app
            ->set(MailerInterface::class, $mailer)
            ->set(TransportInterface::class, $transport);
    }
}
