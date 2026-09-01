<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final class OpenAiWebhookRejectionLogger
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function request(
        ServerRequestInterface $request,
        string $reason,
    ): void {
        $this->digest(
            hash('sha256', $request->getHeaderLine('webhook-id')),
            $reason,
        );
    }

    public function digest(string $messageDigest, string $reason): void
    {
        $this->logger?->warning('OpenAI webhook rejected', [
            'provider' => 'openai',
            'reason' => $reason,
            'message_digest' => $messageDigest,
        ]);
    }
}
