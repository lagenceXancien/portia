<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Email;

use Easy\Container\Attributes\Inject;
use Option\Infrastructure\OptionResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;
use Shared\Infrastructure\Email\Attachment;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;
use Twig\Loader\FilesystemLoader;

class EmailService
{
    /** Attempts to hand an e-mail to the transport before giving up (C2-37). */
    public const DELIVERY_ATTEMPTS = 3;

    public function __construct(
        private TransportInterface $transport,
        private FilesystemLoader $loader,
        private Environment $twig,
        private OptionResolver $optionResolver,

        #[Inject('config.dirs.root')]
        private string $rootDir,

        private ?LoggerInterface $logger = null,

        #[Inject('option.mail.from.address')]
        private ?string $fromAddress = null,

        #[Inject('option.mail.from.name')]
        private ?string $fromName = null,
    ) {}

    /**
     * Renders the template and hands the e-mail to the transport. A transport
     * failure is retried, then reported: the error is never swallowed, so a
     * caller for whom the e-mail matters can fail its own operation (C2-37).
     *
     * @throws EmailDeliveryException
     */
    public function sendTemplate(
        string|array $to,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null
    ): void {
        if (is_null($data)) {
            $data = [];
        }

        $data = array_merge(
            $data,
            $this->optionResolver->getOptionMap()
        );

        if (is_null($attachments)) {
            $attachments = [];
        }

        if (
            isset($data['locale'])
            && is_dir($this->rootDir . '/resources/emails/' . $data['locale'])
        ) {
            // Prepend the locale directory to the loader
            $this->loader->prependPath($this->rootDir . '/resources/emails/' . $data['locale'], "emails");
        }

        try {
            $email = $this->createEmail();
            $email->to(...(is_array($to) ? $to : [$to]));

            if ($template) {
                // Render the template to get both subject and content
                $wrapper = $this->twig->load($template);

                // Get subject from the template
                $subject = trim($wrapper->renderBlock('subject', $data));

                // Get content from the template
                $content = $wrapper->render($data);
                $email
                    ->subject($subject)
                    ->html($content);
            }

            /** @var Attachment $attachment */
            foreach ($attachments as $attachment) {
                $email->attach(
                    $attachment->content,
                    $attachment->name,
                    $attachment->contentType
                );
            }
        } catch (Throwable $th) {
            // A template or address error does not improve by retrying.
            $this->alert($template, 1, $th);
            throw new EmailDeliveryException($template, 1, $th);
        }

        $this->deliver($email, $template);
    }

    /** @throws EmailDeliveryException */
    private function deliver(Email $email, ?string $template): void
    {
        for ($attempt = 1; $attempt <= self::DELIVERY_ATTEMPTS; $attempt++) {
            try {
                $this->transport->send($email);
                return;
            } catch (TransportExceptionInterface $th) {
                if ($attempt === self::DELIVERY_ATTEMPTS) {
                    $this->alert($template, $attempt, $th);
                    throw new EmailDeliveryException($template, $attempt, $th);
                }

                $this->logger?->warning('E-mail transport failed, retrying.', [
                    'event' => 'email_delivery_retry',
                    'template' => $template,
                    'attempt' => $attempt,
                    'exception' => $th,
                ]);
                $this->pauseBeforeRetry($attempt);
            } catch (Throwable $th) {
                $this->alert($template, $attempt, $th);
                throw new EmailDeliveryException($template, $attempt, $th);
            }
        }
    }

    /** The alert the operators watch for (HIGH_AVAILABILITY.md, section 6): no address, no content. */
    private function alert(?string $template, int $attempts, Throwable $error): void
    {
        $this->logger?->critical('E-mail delivery failed.', [
            'event' => 'email_delivery_failed',
            'template' => $template,
            'attempts' => $attempts,
            'exception' => $error,
        ]);
    }

    protected function pauseBeforeRetry(int $attempt): void
    {
        usleep(250_000 * $attempt);
    }

    private function createEmail(): Email
    {
        $email = new Email();

        if ($this->fromAddress) {
            $email->from(new Address(
                $this->fromAddress,
                $this->fromName ?: ''
            ));
        }

        return $email;
    }
}
