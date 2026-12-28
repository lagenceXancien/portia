<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** An MCP server without a network: every tools/call goes to $answer (tool, arguments), which returns the result. */
final class FakeMcpServer implements GuardedClientInterface
{
    /** @param Closure(string,array<string,mixed>):array<string,mixed> $answer */
    public function __construct(private Closure $answer)
    {
    }

    public function sendStreaming(RequestInterface $request): StreamedResponse
    {
        $asked = json_decode((string) $request->getBody(), true);
        $params = (array) ($asked['params'] ?? []);
        $result = $asked['method'] === 'tools/call'
            ? ($this->answer)((string) $params['name'], (array) ($params['arguments'] ?? []))
            : ['capabilities' => ['tools' => []], 'serverInfo' => ['name' => 'fictif', 'version' => '1']];
        $http = new MockHttpClient(new MockResponse((string) json_encode(
            ['jsonrpc' => '2.0', 'id' => $asked['id'] ?? null, 'result' => $result],
        )));
        $response = $http->request('POST', 'https://mcp.example.com');

        return new StreamedResponse($http, $response, 200, ['content-type' => ['application/json']], 5.0, 1_000_000);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->sendStreaming($request)->toPsrResponse(new ResponseFactory(), new StreamFactory());
    }

    public function withHttpsOnly(): static
    {
        return $this;
    }

    public function withMaxBytes(int $bytes): static
    {
        return $this;
    }

    public function withMaxDuration(float $seconds): static
    {
        return $this;
    }

    public function withIdleTimeout(float $seconds): static
    {
        return $this;
    }
}
