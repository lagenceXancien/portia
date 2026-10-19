<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * What a server says about itself on discovery or initialisation.
 *
 * All self-reported and unverified. The name and version are for display;
 * the instructions are natural-language text aimed at a model and are
 * third-party content like any tool description -- never merged into the
 * application's own instructions unsanitised.
 */
final class ServerInfo
{
    /**
     * @param array<string,mixed> $capabilities
     */
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $version,
        public readonly array $capabilities,
        public readonly ?string $instructions,
    ) {
    }

    /**
     * @param array<string,mixed> $result An InitializeResult or DiscoverResult.
     */
    public static function fromResult(array $result, bool $modern): self
    {
        $info = $modern
            ? ($result['_meta']['io.modelcontextprotocol/serverInfo'] ?? [])
            : ($result['serverInfo'] ?? []);
        $info = is_array($info) ? $info : [];

        return new self(
            is_string($info['name'] ?? null) ? mb_substr($info['name'], 0, 255) : null,
            is_string($info['version'] ?? null) ? mb_substr($info['version'], 0, 64) : null,
            is_array($result['capabilities'] ?? null) ? $result['capabilities'] : [],
            is_string($result['instructions'] ?? null) ? $result['instructions'] : null,
        );
    }

    public function supportsTools(): bool
    {
        return array_key_exists('tools', $this->capabilities);
    }
}
