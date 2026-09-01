<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\PublicHttpResponse;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;

/**
 * Credential-free boundary for generated provider assets.
 *
 * Provider API clients must never be used to download media. This fetcher
 * delegates DNS/IP pinning, redirect revalidation, timeouts and response-size
 * limits to PublicHttpFetcher, then adds provider host and MIME allowlists.
 */
final class ProviderMediaFetcher
{
    private const FAL_HOSTS = ['.fal.media'];
    private const LUMA_HOSTS = ['.cdn-luma.com'];
    private const XAI_IMAGE_HOSTS = [
        'files-cdn.x.ai',
        'imgen.x.ai',
    ];
    private const AIMLAPI_MEDIA_HOSTS = ['cdn.aimlapi.com'];

    private const IMAGE_TYPES = [
        'image/gif',
        'image/jpeg',
        'image/png',
        'image/svg+xml',
        'image/webp',
    ];
    private const AUDIO_TYPES = [
        'audio/aac',
        'audio/flac',
        'audio/m4a',
        'audio/mp3',
        'audio/mpeg',
        'audio/mp4',
        'audio/ogg',
        'audio/wav',
        'audio/webm',
        'audio/x-m4a',
        'audio/x-wav',
    ];
    private const VIDEO_TYPES = [
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'video/x-m4v',
    ];

    private const MAX_IMAGE_BYTES = 25 * 1024 * 1024;
    private const MAX_AUDIO_BYTES = 100 * 1024 * 1024;
    private const MAX_VIDEO_BYTES = 128 * 1024 * 1024;

    public function __construct(
        private PublicHttpFetcher $fetcher,
        #[Inject('config.security.provider_remote_assets_enabled')]
        private bool $enabled = false,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function fetchFalImage(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'falai',
            $url,
            self::FAL_HOSTS,
            self::IMAGE_TYPES,
            self::MAX_IMAGE_BYTES,
            'image',
        );
    }

    public function fetchFalAudio(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'falai',
            $url,
            self::FAL_HOSTS,
            self::AUDIO_TYPES,
            self::MAX_AUDIO_BYTES,
            'audio',
        );
    }

    public function fetchFalVideo(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'falai',
            $url,
            self::FAL_HOSTS,
            self::VIDEO_TYPES,
            self::MAX_VIDEO_BYTES,
            'video',
        );
    }

    public function fetchLumaImage(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'luma',
            $url,
            self::LUMA_HOSTS,
            self::IMAGE_TYPES,
            self::MAX_IMAGE_BYTES,
            'image',
        );
    }

    public function fetchLumaVideo(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'luma',
            $url,
            self::LUMA_HOSTS,
            self::VIDEO_TYPES,
            self::MAX_VIDEO_BYTES,
            'video',
        );
    }

    public function fetchXaiImage(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'xai',
            $url,
            self::XAI_IMAGE_HOSTS,
            self::IMAGE_TYPES,
            self::MAX_IMAGE_BYTES,
            'image',
        );
    }

    public function fetchAimlapiAudio(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'aimlapi',
            $url,
            self::AIMLAPI_MEDIA_HOSTS,
            self::AUDIO_TYPES,
            self::MAX_AUDIO_BYTES,
            'audio',
        );
    }

    public function fetchAimlapiImage(string $url): PublicHttpResponse
    {
        return $this->fetch(
            'aimlapi',
            $url,
            self::AIMLAPI_MEDIA_HOSTS,
            self::IMAGE_TYPES,
            self::MAX_IMAGE_BYTES,
            'image',
        );
    }

    /**
     * @param list<string> $hosts
     * @param list<string> $contentTypes
     */
    private function fetch(
        string $provider,
        string $url,
        array $hosts,
        array $contentTypes,
        int $maxBytes,
        string $mediaKind,
    ): PublicHttpResponse {
        if (!$this->enabled) {
            $this->logRejection($provider, $url, 'feature_disabled');
            throw new ApiException('Remote provider assets are temporarily disabled.');
        }

        $parts = parse_url(trim($url));
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
        ) {
            $this->logRejection($provider, $url, 'origin');
            throw new ApiException('Provider assets must use a secure HTTPS origin.');
        }

        try {
            $response = $this->fetcher->fetch(
                $url,
                $maxBytes,
                PublicHttpFetcher::DEFAULT_MAX_REDIRECTS,
                $hosts,
                true,
            );
        } catch (\Throwable $error) {
            $this->logRejection($provider, $url, 'network_policy');
            throw new ApiException(
                'Provider asset did not pass the network security policy.',
                previous: $error,
            );
        }

        $contentType = strtolower(trim(strtok($response->contentType, ';') ?: ''));
        if (!in_array($contentType, $contentTypes, true)) {
            $this->logRejection($provider, $url, 'content_type');
            throw new ApiException('Provider returned an unexpected asset type.');
        }

        $body = $response->body;
        if ($mediaKind === 'image' && $contentType === 'image/svg+xml') {
            $svg = ProviderSvgSanitizer::sanitize($body);
            $body = $svg->contents;
            $media = new ProviderMediaType('image/svg+xml', 'svg');
        } else {
            $media = match ($mediaKind) {
                'audio' => ProviderMediaInspector::inspectAudio($body, $contentType),
                'video' => ProviderMediaInspector::inspectVideo($body, $contentType),
                default => ProviderMediaInspector::inspectImage($body, $contentType),
            };
        }

        return new PublicHttpResponse(
            $body,
            $media->contentType,
            $response->url,
            $response->status,
        );
    }

    private function logRejection(
        string $provider,
        string $url,
        string $reason,
    ): void {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || preg_match('/[^a-z0-9.:-]/', $host)) {
            $host = 'invalid';
        }

        $this->logger?->warning('Provider asset request rejected', [
            'provider' => $provider,
            'reason' => $reason,
            'host' => $host,
            'url_digest' => hash('sha256', $url),
        ]);
    }
}
