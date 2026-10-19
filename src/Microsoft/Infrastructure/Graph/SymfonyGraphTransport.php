<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class SymfonyGraphTransport implements GraphTransportInterface
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    public function send(GraphTransportRequest $request): GraphTransportResponse
    {
        try {
            $response = $this->client->request($request->method, $request->url, [
                'headers' => $request->headers,
                'body' => $request->body ?? '',
                'timeout' => $request->connectTimeoutSeconds,
                'max_duration' => $request->responseTimeoutSeconds,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $headers = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                $headers[strtolower($name)] = implode(', ', $values);
            }

            return new GraphTransportResponse($status, $headers, $response->getContent(false));
        } catch (TransportExceptionInterface $error) {
            throw new GraphTransportException(
                !in_array($request->method, ['GET', 'HEAD'], true),
            );
        }
    }
}
