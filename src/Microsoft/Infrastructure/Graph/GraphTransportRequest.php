<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

final readonly class GraphTransportRequest
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?string $body,
        public float $connectTimeoutSeconds,
        public float $responseTimeoutSeconds,
    ) {
    }

    /** @return array{method:string,url_host:string,headers:array<string,string>,body:string} */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower($name), ['authorization', 'cookie'], true)) {
                $headers[$name] = '[redacted]';
            }
        }

        return [
            'method' => $this->method,
            'url_host' => (string) parse_url($this->url, PHP_URL_HOST),
            'headers' => $headers,
            'body' => $this->body === null ? '' : '[redacted]',
        ];
    }
}
