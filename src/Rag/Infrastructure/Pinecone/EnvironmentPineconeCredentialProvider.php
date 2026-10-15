<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use Easy\Container\Attributes\Inject;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use RuntimeException;

final readonly class EnvironmentPineconeCredentialProvider implements RagProviderCredentialProviderInterface
{
    public function __construct(
        #[Inject('option.pinecone.api_key')]
        private ?string $configuredKey = null,
    ) {
    }

    public function apiKey(): string
    {
        // The encrypted Avatawork option is the primary configuration path.
        // The environment fallback keeps existing deployments working while
        // they are migrated to the administration secret store.
        $key = trim($this->configuredKey ?? (string) (getenv('PINECONE_API_KEY') ?: ''));
        if ($key === '' || strlen($key) < 20 || preg_match('/[\r\n]/', $key) === 1) {
            throw new RuntimeException('PINECONE_CREDENTIAL_UNAVAILABLE');
        }

        return $key;
    }

    public function keyFingerprint(): string
    {
        return substr(hash('sha256', $this->apiKey()), 0, 16);
    }
}
