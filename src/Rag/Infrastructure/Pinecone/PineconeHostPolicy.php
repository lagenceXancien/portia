<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use Rag\Application\Contracts\RagAssistantReference;

final readonly class PineconeHostPolicy
{
    private const CONTROL_HOST = 'api.pinecone.io';

    public function control(string $path): string
    {
        if (!str_starts_with($path, '/assistant/') || str_contains($path, '..')) {
            throw new PineconeClientException('PINECONE_URL_REJECTED');
        }

        return 'https://' . self::CONTROL_HOST . $path;
    }

    public function data(RagAssistantReference $assistant, string $path): string
    {
        $base = $this->validateDataHost($assistant->dataHost);
        if (!str_starts_with($path, '/assistant/') || str_contains($path, '..')) {
            throw new PineconeClientException('PINECONE_URL_REJECTED');
        }

        return $base . $path;
    }

    public function validateDataHost(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (
            ($parts['scheme'] ?? null) !== 'https'
            || $host === ''
            || !str_ends_with($host, '.pinecone.io')
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || !in_array((string) ($parts['path'] ?? ''), ['', '/'], true)
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new PineconeClientException('PINECONE_HOST_REJECTED');
        }

        return 'https://' . $host;
    }
}
