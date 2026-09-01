<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\State;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use stdClass;

final class OpenAiVideoDetailsReader
{
    public function __construct(
        private Client $client,
        private OpenAiProviderTools $tools,
    ) {
    }

    public function read(stdClass $payload): OpenAiVideoDetails
    {
        [$type, $externalId] = $this->eventIdentity($payload);
        $response = $this->client->sendRequest(
            'GET',
            '/v1/videos/' . rawurlencode($externalId),
        );

        return new OpenAiVideoDetails(
            $externalId,
            $this->state($type),
            $this->decodeDetails($response),
        );
    }

    /** @return array{string,string} */
    private function eventIdentity(stdClass $payload): array
    {
        $type = $payload->type ?? null;
        $data = $payload->data ?? null;
        $externalId = $data instanceof stdClass ? ($data->id ?? null) : null;
        if (!is_string($type) || !is_string($externalId)) {
            throw new ApiException('OpenAI returned an invalid webhook payload.');
        }

        return [$type, $externalId];
    }

    private function state(string $type): State
    {
        return match ($type) {
            'video.completed' => State::COMPLETED,
            'video.failed' => State::FAILED,
            default => throw new ApiException(
                'OpenAI returned an unsupported webhook event.',
            ),
        };
    }

    private function decodeDetails(ResponseInterface $response): stdClass
    {
        try {
            $details = json_decode(
                $this->tools->read($response),
                false,
                64,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $error) {
            throw new ApiException(
                'OpenAI returned invalid video details.',
                previous: $error,
            );
        }

        if (!$details instanceof stdClass) {
            throw new ApiException('OpenAI returned invalid video details.');
        }

        return $details;
    }
}
