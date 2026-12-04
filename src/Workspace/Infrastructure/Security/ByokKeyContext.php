<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use SensitiveParameter;
use Workspace\Domain\ValueObjects\ByokProvider;

/** Request-scoped plaintext holder cleared by ByokMiddleware in a finally. */
final class ByokKeyContext
{
    /** @var array<string,string> */
    private array $keys = [];

    public function set(
        ByokProvider $provider,
        #[SensitiveParameter] ?string $secret,
    ): void {
        $this->clearProvider($provider);
        if ($secret !== null && $secret !== '') {
            $this->keys[$provider->value] = $secret;
        }
    }

    public function get(ByokProvider $provider): ?string
    {
        return $this->keys[$provider->value] ?? null;
    }

    /**
     * The keys held now, for work that outlives the request (AfterResponse).
     *
     * @return array<string,string>
     */
    public function snapshot(): array
    {
        return $this->keys;
    }

    /** @param array<string,string> $keys taken by snapshot() */
    public function restore(#[SensitiveParameter] array $keys): void
    {
        $this->clear();
        $this->keys = $keys;
    }

    public function clear(): void
    {
        foreach (ByokProvider::cases() as $provider) {
            $this->clearProvider($provider);
        }
    }

    /** @return array{openai:string,anthropic:string} */
    public function __debugInfo(): array
    {
        return [
            'openai' => isset($this->keys[ByokProvider::OpenAI->value])
                ? '[REDACTED]' : '[UNSET]',
            'anthropic' => isset($this->keys[ByokProvider::Anthropic->value])
                ? '[REDACTED]' : '[UNSET]',
        ];
    }

    private function clearProvider(ByokProvider $provider): void
    {
        if (isset($this->keys[$provider->value])) {
            sodium_memzero($this->keys[$provider->value]);
            unset($this->keys[$provider->value]);
        }
    }
}
