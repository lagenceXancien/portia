<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Easy\Container\Attributes\Inject;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSubscriberEntity;

class PublicationUrlGenerator
{
    public function __construct(
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?bool $isSecure = null,
    ) {
    }

    public function baseUrl(): string
    {
        $scheme = $this->isSecure ? 'https' : 'http';
        $domain = $this->domain ?: 'localhost';
        return $scheme . '://' . $domain;
    }

    public function blogUrl(): string
    {
        return $this->baseUrl() . '/blog';
    }

    public function postUrl(PublicationPostEntity $post): string
    {
        return $this->blogUrl() . '/' . $post->getSlug();
    }

    public function confirmUrl(PublicationSubscriberEntity $subscriber): string
    {
        return $this->blogUrl() . '/confirm/' . $subscriber->getConfirmToken();
    }

    public function unsubscribeUrl(PublicationSubscriberEntity $subscriber): string
    {
        return $this->blogUrl() . '/unsubscribe/' . $subscriber->getUnsubscribeToken();
    }
}
