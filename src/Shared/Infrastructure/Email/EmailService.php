<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Email;

use Easy\Container\Attributes\Inject;
use Option\Infrastructure\OptionResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Twig\Environment;
use Shared\Infrastructure\Email\Attachment;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;
use Twig\Loader\FilesystemLoader;

class EmailService
{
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

        private ?LocaleTranslator $locales = null,
    ) {}

    public function sendTemplate(
        string|array $recipients,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null
    ): void {
        try {
            $this->sendTemplateOrFail(
                $recipients,
                $template,
                $data,
                $attachments
            );
        } catch (Throwable) {
            // Already reported as a critical alert by sendTemplateOrFail(): a
            // best-effort message never fails the action that triggered it.
        }
    }

    /**
     * Sends a template while preserving transport failures for durable jobs.
     * Existing request/response callers should keep using sendTemplate().
     */
    public function sendTemplateOrFail(
        string|array $recipients,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null,
        ?string $messageId = null,
    ): void {
        if (is_null($data)) {
            $data = [];
        }

        // The recipient's language, when the caller knows it.
        $locale = is_string($data['locale'] ?? null) ? $data['locale'] : null;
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

        $email = $this->createEmail();
        $email->to(
            ...(is_array($recipients) ? $recipients : [$recipients])
        );
        if ($messageId !== null) {
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
        }

        if ($template) {
            // Render the template to get both subject and content
            $wrapper = $this->twig->load($template);
            $render = static fn (): array => [
                trim($wrapper->renderBlock('subject', $data)),
                $wrapper->render($data),
            ];
            [$subject, $content] = $this->locales
                ? $this->locales->within($locale, $render)
                : $render();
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

        $this->deliver($email, $template);
    }

    /**
     * Hands the message to the transport. A failure is never silent: it is
     * logged as a critical email_delivery_failed alert, then rethrown for the
     * callers whose outcome depends on it (audit C2-37).
     */
    private function deliver(Email $email, ?string $template): void
    {
        try {
            $this->transport->send($email);
        } catch (Throwable $error) {
            $this->logger?->critical('E-mail delivery failed.', [
                'event' => 'email_delivery_failed',
                'template' => $template,
                'recipients' => count($email->getTo()),
                'exception' => $error,
            ]);

            throw $error;
        }
    }

    /** A plain-text message, for operations alerts that must not depend on a template. */
    public function sendTextOrFail(array $recipients, string $subject, string $text): void
    {
        $this->transport->send($this->createEmail()->to(...$recipients)->subject($subject)->text($text));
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
