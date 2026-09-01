<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use Ai\Domain\Exceptions\DomainException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Isolates xAI's video request boundary and its bounded media adapters.
 */
final class VideoProviderGateway
{
    private ProviderResponseReader $responses;

    public function __construct(private Client $client)
    {
        $this->responses = new ProviderResponseReader();
    }

    public function encodeFrame(UploadedFileInterface $frame): string
    {
        $validated = new ProviderImageUpload($frame);

        return 'data:' . $validated->contentType . ';base64,'
            . base64_encode($validated->contents);
    }

    /** @param array<string,mixed> $body */
    public function startGeneration(array $body): string
    {
        $response = $this->client->sendRequest(
            'POST',
            '/v1/videos/generations',
            $body
        );
        $data = json_decode($this->responses->read($response));
        $requestId = is_object($data)
            ? trim((string) ($data->request_id ?? ''))
            : '';
        if (preg_match('/\A[a-zA-Z0-9_-]{1,255}\z/D', $requestId) !== 1) {
            throw new DomainException(
                'xAI returned an invalid video request identifier.',
            );
        }

        return $requestId;
    }
}
