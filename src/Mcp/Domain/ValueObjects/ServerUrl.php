<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The address an MCP server accepts requests at.
 *
 * Checked for shape only. Whether the address is safe to contact -- public,
 * not the server's own network -- depends on DNS at the moment of the
 * request, so that is decided by the guarded HTTP client on every call, not
 * once here.
 *
 * HTTPS only: every request to a server may carry a bearer token or an API
 * key, and none of those should cross the network in the clear.
 */
#[ORM\Embeddable]
class ServerUrl implements JsonSerializable
{
    public const MAX_LENGTH = 2048;

    #[ORM\Column(type: Types::STRING, name: 'server_url', length: self::MAX_LENGTH)]
    public readonly string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidValueException('The server URL is required.');
        }

        if (strlen($value) > self::MAX_LENGTH) {
            throw new InvalidValueException(sprintf(
                'The server URL must be at most %d characters.',
                self::MAX_LENGTH
            ));
        }

        $parts = parse_url($value);

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidValueException(
                'The server URL is not a valid address.'
            );
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw new InvalidValueException(
                'The server URL must start with https://.'
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            // Credentials belong in request headers, where they are
            // encrypted at rest -- not in a URL that is stored and shown.
            throw new InvalidValueException(
                'The server URL must not contain a username or password. '
                    . 'Add credentials as request headers instead.'
            );
        }

        if (isset($parts['fragment'])) {
            throw new InvalidValueException(
                'The server URL must not contain a "#" fragment.'
            );
        }

        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
