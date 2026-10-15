<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final readonly class PineconeTransportRequest
{
    /** @param array<string,string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?string $jsonBody = null,
        public ?PineconeMultipartFile $multipartFile = null,
        public float $connectTimeoutSeconds = 5.0,
        public float $responseTimeoutSeconds = 30.0,
        public bool $retrySafe = false,
    ) {
    }

    /** @return array{method:string,host:string,headers:string,body:string} */
    public function __debugInfo(): array
    {
        return [
            'method' => $this->method,
            'host' => (string) parse_url($this->url, PHP_URL_HOST),
            'headers' => '[redacted]',
            'body' => '[redacted]',
        ];
    }
}
