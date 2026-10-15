<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Exceptions\ApiException;
use JsonException;

final class WatchJsonPayloadDecoder
{
    public function decode(
        string $json,
        int $depth,
        string $invalidMessage,
    ): mixed {
        $json = trim($json);
        if (
            preg_match(
                '/^```(?:json)?\s*(.*?)\s*```$/is',
                $json,
                $match,
            ) === 1
        ) {
            $json = trim($match[1]);
        }
        try {
            return json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new ApiException($invalidMessage, previous: $error);
        }
    }
}
