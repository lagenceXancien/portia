<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Easy\Container\Attributes\Inject;
use RuntimeException;

final readonly class OpaqueRagReferenceService
{
    public function __construct(
        #[Inject('option.pinecone.is_enabled')]
        private ?bool $operatorEnabled = null,
        #[Inject('option.pinecone.reference_key')]
        private ?string $configuredReferenceKey = null,
    ) {
    }

    public function globallyEnabled(): bool
    {
        return $this->environmentEnabled() && $this->operatorEnabled();
    }

    public function environmentEnabled(): bool
    {
        $value = getenv('PINECONE_GLOBAL_ENABLED');
        if ($value === false) {
            $value = $_ENV['PINECONE_GLOBAL_ENABLED'] ?? false;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public function operatorEnabled(): bool
    {
        return $this->operatorEnabled ?? true;
    }

    public function reference(string $purpose, string $value, int $length = 40): string
    {
        $key = $this->referenceKey();
        if (strlen($key) < 32) {
            throw new RuntimeException('PINECONE_REFERENCE_KEY_UNAVAILABLE');
        }
        if ($purpose === '' || $value === '' || $length < 16 || $length > 64) {
            throw new RuntimeException('PINECONE_REFERENCE_INPUT_INVALID');
        }

        return substr(hash_hmac('sha256', $purpose . "\0" . $value, $key), 0, $length);
    }

    /**
     * Opaque generation marker used only to invalidate local idempotency when
     * the HMAC key is deliberately rotated. It never exposes the key itself.
     */
    public function generation(): string
    {
        return $this->reference('reference-key-generation', 'managed-rag', 32);
    }

    public function hasReferenceKey(): bool
    {
        return strlen($this->referenceKey()) >= 32;
    }

    private function referenceKey(): string
    {
        return trim($this->configuredReferenceKey ?? (string) (getenv('PINECONE_REFERENCE_KEY') ?: ''));
    }
}
