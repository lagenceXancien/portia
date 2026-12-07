<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** Our OpenAI client, sending to kie.ai's GPT (same Responses API). */
class GptClient extends Client
{
    public function __construct(
        private TextTransport $kie,
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        AuthenticatedProviderRequestPolicy $requestPolicy,
    ) {
        parent::__construct($client, $requestFactory, $streamFactory, $requestPolicy);
    }

    #[Override]
    public function sendRequest(
        string $method,
        string $path,
        array $body = [],
        array $params = [],
        array $headers = [],
        int $attempt = 0,
        ?int $timeout = null,
    ): ResponseInterface {
        return $this->kie->send('codex/' . ltrim($path, '/'), $body);
    }
}
