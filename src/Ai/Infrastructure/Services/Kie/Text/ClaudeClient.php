<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

use Ai\Infrastructure\Services\Anthropic\Client;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** Our Anthropic client, sending to kie.ai's Claude (same Messages API). */
class ClaudeClient extends Client
{
    public function __construct(
        private TextTransport $kie,
        ClientInterface $client,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
    ) {
        parent::__construct($client, $requestFactory, $streamFactory);
    }

    #[Override]
    public function sendRequest(string $method, string $path, array $body = [], array $params = [], array $headers = []): ResponseInterface
    {
        return $this->kie->send('claude/' . ltrim($path, '/'), $body);
    }

    #[Override]
    public function hasCustomKey(): bool
    {
        return false;
    }
}
