<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Credentials;

use JsonException;
use Mcp\Domain\ValueObjects\AuthorizationContext;
use Mcp\Infrastructure\OAuth\TokenSet;
use SensitiveParameter;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Everything one user has given a connection to authenticate with: the
 * request header values they entered, and the tokens from signing in along
 * with what is needed to refresh them.
 *
 * Kept as one JSON document in the connection's single encrypted column,
 * and only ever decrypted for the length of a request.
 */
final class Credential
{
    /**
     * @param array<string,string> $headers
     */
    public function __construct(
        #[SensitiveParameter]
        public readonly array $headers = [],
        public readonly ?AuthorizationContext $context = null,
        #[SensitiveParameter]
        public readonly ?TokenSet $tokens = null,
    ) {
    }

    /**
     * A malformed document reads as empty: the user signs in again, rather
     * than the connection failing in some less obvious way.
     */
    public static function fromJson(#[SensitiveParameter] string $json): self
    {
        try {
            $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self();
        }

        if (!is_array($value)) {
            return new self();
        }

        $headers = array_filter(
            is_array($value['headers'] ?? null) ? $value['headers'] : [],
            static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v),
            ARRAY_FILTER_USE_BOTH
        );

        $context = null;
        $tokens = null;

        if (is_array($value['oauth']['context'] ?? null) && is_array($value['oauth']['tokens'] ?? null)) {
            try {
                $context = AuthorizationContext::fromArray($value['oauth']['context']);
                $tokens = TokenSet::fromArray($value['oauth']['tokens']);
            } catch (InvalidValueException) {
                $context = null;
            }
        }

        /** @var array<string,string> $headers */
        return $tokens === null || $context === null
            ? new self($headers)
            : new self($headers, $context, $tokens);
    }

    public function toJson(): string
    {
        $value = ['headers' => (object) $this->headers];

        if ($this->context !== null && $this->tokens !== null) {
            $value['oauth'] = [
                'context' => $this->context->value,
                'tokens' => $this->tokens->toArray(),
            ];
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function isSignedIn(): bool
    {
        return $this->tokens !== null;
    }

    /**
     * @param array<string,string> $headers
     */
    public function withHeaders(#[SensitiveParameter] array $headers): self
    {
        return new self($headers, $this->context, $this->tokens);
    }

    public function withTokens(AuthorizationContext $context, TokenSet $tokens): self
    {
        return new self($this->headers, $context, $tokens);
    }

    /** Signed out; the header values stay. */
    public function withoutTokens(): self
    {
        return new self($this->headers);
    }
}
