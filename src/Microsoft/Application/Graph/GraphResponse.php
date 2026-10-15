<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

use JsonException;

final readonly class GraphResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public string $correlationId,
    ) {
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        try {
            $decoded = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new GraphClientException('GRAPH_RESPONSE_INVALID', 'Microsoft Graph returned an invalid response.', $this->status, $error);
        }
        if (!is_array($decoded)) {
            throw new GraphClientException('GRAPH_RESPONSE_INVALID', 'Microsoft Graph returned an invalid response.', $this->status);
        }

        return $decoded;
    }
}
