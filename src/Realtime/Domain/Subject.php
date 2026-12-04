<?php

declare(strict_types=1);

namespace Realtime\Domain;

use InvalidArgumentException;

/**
 * Who holds a connection: the kind is the name of the authenticator that let it in, so two kinds of
 * subscribers never share a name on the event server, whatever their identifiers.
 */
final class Subject
{
    public readonly string $identifier;

    public function __construct(public readonly string $kind, string $identifier)
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $kind) !== 1) {
            throw new InvalidArgumentException('A kind of subscriber is a short lowercase name.');
        }

        $this->identifier = (new Identifier($identifier))->value;
    }

    /** The name the event server knows this subscriber by. */
    public function user(): string
    {
        return $this->kind . ':' . $this->identifier;
    }
}
