<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use JsonException;
use Mcp\Infrastructure\Client\Exceptions\McpTransportException;
use Mcp\Infrastructure\Client\Exceptions\McpUnauthorizedException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\StreamedResponse;

/**
 * One JSON-RPC exchange over Streamable HTTP, shared by both protocol eras.
 *
 * Every request is its own POST, answered with either a JSON object or an
 * event stream. An event stream may carry other traffic before the answer:
 * progress notifications, which are ignored, and -- from a legacy server --
 * requests of its own such as ping, which must be answered or the server may
 * never send the answer being waited for. That is why the stream is read as
 * it arrives rather than buffered.
 *
 * A legacy server may also close a stream before answering, expecting the
 * client to reconnect with GET and Last-Event-ID to collect the rest.
 *
 * All traffic goes through the guarded HTTP client, HTTPS only: the server's
 * address is user-supplied, and requests carry credentials.
 */
final class Exchange
{
    /** Reconnections after a stream closes early, before giving up. */
    private const MAX_RESUMES = 5;

    /** Longest wait honoured from a server's retry hint, in milliseconds. */
    private const MAX_RETRY_WAIT_MS = 5000;

    private const DEFAULT_RETRY_WAIT_MS = 1000;

    public function __construct(
        private readonly GuardedClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    /**
     * POST a request and wait for the response that answers it.
     *
     * @param array<string,string> $headers Protocol headers for this request.
     * @param array<string,mixed> $message
     * @param bool $resumable Whether a stream that ends early may be resumed:
     *  a legacy-era behaviour; modern streams are not resumable.
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function request(
        Endpoint $endpoint,
        Limits $limits,
        array $headers,
        array $message,
        bool $resumable,
    ): Reply {
        $id = $message['id'];
        $response = $this->send($endpoint, $limits, 'POST', $headers, $message);
        $status = $response->getStatusCode();
        $replyHeaders = $this->headers($response);

        $this->refuseUnauthorized($response);

        if ($status === 202) {
            $response->cancel();
            return new Reply($status, $replyHeaders, null);
        }

        if ($status >= 200 && $status < 300 && $response->getMediaType() === 'text/event-stream') {
            return $this->readStream($endpoint, $limits, $headers, $response, $id, $resumable, $replyHeaders);
        }

        try {
            $body = $response->body();
        } catch (OutboundRequestException $e) {
            throw new McpTransportException($e->getMessage(), 0, $e);
        }

        return new Reply($status, $replyHeaders, JsonRpc::find($body, $id));
    }

    /**
     * POST a notification, which gets no answer beyond its status.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed> $message
     * @throws McpTransportException
     * @throws McpUnauthorizedException
     */
    public function notify(
        Endpoint $endpoint,
        Limits $limits,
        array $headers,
        array $message,
    ): Reply {
        $response = $this->send($endpoint, $limits, 'POST', $headers, $message);
        $response->cancel();
        $this->refuseUnauthorized($response);

        return new Reply($response->getStatusCode(), $this->headers($response), null);
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed> $replyHeaders
     * @throws McpTransportException
     */
    private function readStream(
        Endpoint $endpoint,
        Limits $limits,
        array $headers,
        StreamedResponse $response,
        int|string $id,
        bool $resumable,
        array $replyHeaders,
    ): Reply {
        $parser = new SseParser();

        for ($resumes = 0;; $resumes++) {
            try {
                foreach ($response->chunks() as $chunk) {
                    $answer = $this->handle($endpoint, $headers, $parser->push($chunk), $id);

                    if ($answer !== null) {
                        // Done. Closing now also tells a modern server the
                        // request is over.
                        $response->cancel();
                        return new Reply($response->getStatusCode(), $replyHeaders, $answer);
                    }
                }
            } catch (OutboundRequestException $e) {
                throw new McpTransportException($e->getMessage(), 0, $e);
            }

            $answer = $this->handle($endpoint, $headers, $parser->end(), $id);

            if ($answer !== null) {
                return new Reply($response->getStatusCode(), $replyHeaders, $answer);
            }

            if (!$resumable || $parser->lastEventId() === null || $resumes >= self::MAX_RESUMES) {
                throw new McpTransportException(
                    'The server closed the connection without answering.'
                );
            }

            $wait = min($parser->retry() ?? self::DEFAULT_RETRY_WAIT_MS, self::MAX_RETRY_WAIT_MS);
            usleep($wait * 1000);

            $response = $this->send(
                $endpoint,
                $limits,
                'GET',
                $headers + ['Last-Event-ID' => $parser->lastEventId()],
                null
            );
            $this->refuseUnauthorized($response);

            if ($response->getStatusCode() !== 200 || $response->getMediaType() !== 'text/event-stream') {
                $response->cancel();

                throw new McpTransportException(
                    'The server closed the connection without answering, and '
                        . 'could not be reconnected to.'
                );
            }

            $parser = new SseParser($parser->lastEventId());
        }
    }

    /**
     * Act on a batch of events: answer the server's own requests, skip
     * notifications, and return the response to $id if it is among them.
     *
     * @param array<string,string> $headers
     * @param list<SseEvent> $events
     * @return array<string,mixed>|null
     */
    private function handle(Endpoint $endpoint, array $headers, array $events, int|string $id): ?array
    {
        foreach ($events as $event) {
            $message = json_decode($event->data, true, 128);

            if (!is_array($message)) {
                // A priming event with empty data, or something that is not
                // JSON-RPC at all. Nothing to act on.
                continue;
            }

            if (JsonRpc::answers($message, $id)) {
                return $message;
            }

            if (JsonRpc::isRequest($message)) {
                $this->answerServer($endpoint, $headers, $message);
            }

            // Anything else is a notification about the request's progress,
            // which nothing here needs.
        }

        return null;
    }

    /**
     * Reply to a request the server sent in the middle of a stream.
     *
     * Only ping is answered with success: the only capability this client
     * declares is showing interfaces, which a server never asks for mid-call,
     * so it has no business asking for anything else, and saying so promptly
     * beats leaving it waiting.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed> $request
     */
    private function answerServer(Endpoint $endpoint, array $headers, array $request): void
    {
        $answer = $request['method'] === 'ping'
            ? ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => new \stdClass()]
            : [
                'jsonrpc' => '2.0',
                'id' => $request['id'],
                'error' => ['code' => ProtocolVersions::METHOD_NOT_FOUND, 'message' => 'Method not found'],
            ];

        try {
            $this->send($endpoint, Limits::listing(), 'POST', $headers, $answer)->cancel();
        } catch (McpTransportException) {
            // Best effort. If the server needed this and did not get it, the
            // stream will go quiet and the idle timeout will say so.
        }
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $message
     * @throws McpTransportException
     */
    private function send(
        Endpoint $endpoint,
        Limits $limits,
        string $method,
        array $headers,
        ?array $message,
    ): StreamedResponse {
        $request = $this->requests
            ->createRequest($method, $endpoint->url->value)
            ->withHeader(
                'Accept',
                $message === null ? 'text/event-stream' : 'application/json, text/event-stream'
            );

        if ($message !== null) {
            try {
                $body = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (JsonException $e) {
                throw new McpTransportException('The request could not be encoded.', 0, $e);
            }

            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream($body));
        }

        // The endpoint's credentials first; protocol headers last, so a
        // user-configured header can never override them.
        $request = $this->withHeaders($request, $endpoint->headers);
        $request = $this->withHeaders($request, $headers);

        try {
            return $limits->apply($this->http)->withHttpsOnly()->sendStreaming($request);
        } catch (OutboundRequestException $e) {
            throw new McpTransportException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string,string> $headers
     */
    private function withHeaders(RequestInterface $request, array $headers): RequestInterface
    {
        foreach ($headers as $name => $value) {
            try {
                $request = $request->withHeader($name, $value);
            } catch (\InvalidArgumentException $e) {
                throw new McpTransportException(
                    sprintf('The "%s" header has a value that cannot be sent.', $name),
                    0,
                    $e
                );
            }
        }

        return $request;
    }

    /**
     * @throws McpUnauthorizedException
     */
    private function refuseUnauthorized(StreamedResponse $response): void
    {
        $status = $response->getStatusCode();

        if ($status === 401 || $status === 403) {
            $response->cancel();

            throw new McpUnauthorizedException(
                $status,
                $response->getHeaderLine('www-authenticate')
            );
        }
    }

    /**
     * @return array<string,string>
     */
    private function headers(StreamedResponse $response): array
    {
        $headers = [];

        foreach (['mcp-session-id', 'www-authenticate', 'content-type'] as $name) {
            $value = $response->getHeaderLine($name);

            if ($value !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
