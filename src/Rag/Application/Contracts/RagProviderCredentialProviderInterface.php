<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

interface RagProviderCredentialProviderInterface
{
    public function apiKey(): string;
    public function keyFingerprint(): string;
}
