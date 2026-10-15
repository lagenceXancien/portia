<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The OAuth scopes to ask for when signing in, space-separated.
 *
 * Unset, the connector asks for every scope the server lists -- for Gmail
 * that includes full mailbox access, the widest consent screen there is and
 * the hardest for the provider to approve. Set, it asks for just these,
 * unless the server's refusal names the scope a request needed.
 */
#[ORM\Embeddable]
class OAuthScopes implements JsonSerializable
{
    public const MAX_LENGTH = 1024;

    #[ORM\Column(type: Types::STRING, name: 'oauth_scopes', length: self::MAX_LENGTH, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $scopes = array_values(array_unique(array_filter(
            preg_split('/[\s,]+/', trim((string) $value)) ?: [],
            fn(string $scope) => $scope !== ''
        )));

        foreach ($scopes as $scope) {
            // RFC 6749 section 3.3: printable ASCII, no space, quote or backslash.
            if (!preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/', $scope)) {
                throw new InvalidValueException('Scopes may only hold printable characters, separated by spaces.');
            }
        }

        $joined = implode(' ', $scopes);

        if (strlen($joined) > self::MAX_LENGTH) {
            throw new InvalidValueException(sprintf(
                'Scopes must be at most %d characters in total.',
                self::MAX_LENGTH
            ));
        }

        $this->value = $joined === '' ? null : $joined;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
