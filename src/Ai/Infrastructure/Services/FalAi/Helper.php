<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Easy\Container\Attributes\Inject;

class Helper
{
    public function __construct(
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private ?string $isSecure = null,
        #[Inject('config.security.provider_webhooks_enabled')]
        private bool $webhooksEnabled = false,
    ) {
    }

    public function getCallBackUrl(VideoEntity|ImageEntity $video): ?string
    {
        if (
            !$this->webhooksEnabled
            || !filter_var($this->isSecure, FILTER_VALIDATE_BOOLEAN)
        ) {
            return null;
        }

        $domain = strtolower(rtrim(trim((string) $this->domain), '.'));
        $candidate = 'https://' . $domain;
        $parts = parse_url($candidate);
        if (
            !is_array($parts)
            || ($parts['host'] ?? null) !== $domain
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['path'])
            || $domain === 'localhost'
            || filter_var($domain, FILTER_VALIDATE_IP)
            || filter_var(
                $domain,
                FILTER_VALIDATE_DOMAIN,
                FILTER_FLAG_HOSTNAME,
            ) === false
        ) {
            return null;
        }

        return sprintf(
            'https://%s/webhooks/falai/%s',
            $domain,
            $video->getId()->getValue(),
        );
    }
}
