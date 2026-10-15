<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Entities\PublicationSubscriberEntity;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Twig\Environment;

class PublicationMailer
{
    public function __construct(
        private TransportInterface $transport,
        private Environment $twig,
        #[Inject('option.mail.from.address')]
        private ?string $defaultFromAddress = null,
        #[Inject('option.mail.from.name')]
        private ?string $defaultFromName = null,
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?bool $isSecure = null,
        private ?LoggerInterface $logger = null,
        private ?LocaleTranslator $locales = null,
    ) {
    }

    public function sendConfirmation(PublicationSiteEntity $site, PublicationSubscriberEntity $subscriber, string $confirmUrl): bool
    {
        $subject = __('Confirm your subscription to :site', [':site' => $site->getTitle()]);
        $html = $this->render('@emails/blog-confirm-subscription.twig', [
            'site' => $site,
            'subscriber' => $subscriber,
            'confirm_url' => $confirmUrl,
        ]);

        return $this->send($site, $subscriber->getEmail(), $subject, $html);
    }

    public function sendPost(PublicationSiteEntity $site, PublicationPostEntity $post, PublicationSubscriberEntity $subscriber, string $unsubscribeUrl): bool
    {
        $subject = $post->getEmailSubject() ?: $post->getTitle();
        $html = $this->render('@emails/blog-post.twig', [
            'site' => $site,
            'post' => $post,
            'subscriber' => $subscriber,
            'unsubscribe_url' => $unsubscribeUrl,
            'post_url' => $this->postUrl($post),
            'cover_image_url' => $this->coverImageUrl($post),
        ]);

        return $this->send($site, $subscriber->getEmail(), $subject, $html);
    }

    public function sendPreview(PublicationSiteEntity $site, PublicationPostEntity $post, string $to): bool
    {
        $subject = '[Test] ' . ($post->getEmailSubject() ?: $post->getTitle());
        $html = $this->render('@emails/blog-post.twig', [
            'site' => $site,
            'post' => $post,
            'subscriber' => null,
            'unsubscribe_url' => null,
            'is_test' => true,
            'post_url' => $this->postUrl($post),
            'cover_image_url' => $this->coverImageUrl($post),
        ]);

        return $this->send($site, $to, $subject, $html);
    }

    /** The cron sends newsletters without a request, hence without a translator. */
    private function render(string $template, array $data): string
    {
        $render = fn (): string => $this->twig->render($template, $data);

        return $this->locales ? $this->locales->within(null, $render) : $render();
    }

    private function send(PublicationSiteEntity $site, string $to, string $subject, string $html): bool
    {
        try {
            $email = new Email();

            $fromAddress = $site->getSenderEmail() ?: $this->defaultFromAddress;
            $fromName = $site->getSenderName() ?: $this->defaultFromName ?: '';

            if ($fromAddress) {
                $email->from(new Address($fromAddress, $fromName));
            }

            if ($site->getReplyToEmail()) {
                $email->replyTo($site->getReplyToEmail());
            }

            $email->to($to);
            $email->subject($subject);
            $email->html($html);

            $this->transport->send($email);
            return true;
        } catch (Throwable $th) {
            $this->logger?->error('Failed to send publication email', [
                'exception' => $th,
                'to' => $to,
                'subject' => $subject,
            ]);

            return false;
        }
    }

    private function postUrl(PublicationPostEntity $post): string
    {
        $scheme = $this->isSecure ? 'https' : 'http';
        $domain = $this->domain ?: 'localhost';

        return sprintf('%s://%s/blog/%s', $scheme, $domain, $post->getSlug());
    }

    private function coverImageUrl(PublicationPostEntity $post): ?string
    {
        $cover = $post->getCoverImage();
        if (!$cover) {
            return null;
        }

        if (str_starts_with($cover, 'http://') || str_starts_with($cover, 'https://')) {
            return $cover;
        }

        $scheme = $this->isSecure ? 'https' : 'http';
        $domain = $this->domain ?: 'localhost';

        return sprintf('%s://%s%s', $scheme, $domain, $cover);
    }
}
