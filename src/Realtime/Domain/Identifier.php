<?php

declare(strict_types=1);

namespace Realtime\Domain;

use InvalidArgumentException;

/** What names a subscriber or the thing a channel is about: a UUID or a key, never free text. */
final class Identifier
{
    public readonly string $value;

    public function __construct(string $value)
    {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value) !== 1) {
            throw new InvalidArgumentException('An identifier holds 1 to 64 letters, digits, "-" or "_".');
        }

        $this->value = $value;
    }
}
