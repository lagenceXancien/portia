<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use JsonException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Shared\Infrastructure\Http\Exceptions\OutboundRequestException;
use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * The requests signing in makes: metadata lookups, client registration and
 * token requests.
 *
 * Every address involved -- metadata documents, authorization servers,
 * token endpoints -- comes from a server someone added by URL, so all of it
 * goes through the guarded client, HTTPS only, with small caps: these are
 * short JSON documents.
 */
final class OAuthHttp
{
    private const MAX_BYTES = 256 * 1024;
    private const MAX_DURATION = 20.0;

    public function __construct(
        private readonly GuardedClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    /**
     * Fetch a JSON document.
     *
     * @return array<string,mixed>|null The document; null when the server
     *  answered, but not with a JSON object (a 404, an HTML page).
     * @throws OAuthException The address was refused or unreachable.
     */
    public function getJson(string $url): ?array
    {
        $response = $this->send(
            $this->requests->createRequest('GET', $url)
                ->withHeader('Accept', 'application/json')
        );

        return $response[0] === 200 ? $response[1] : null;
    }

    /**
     * POST a JSON body.
     *
     * @param array<string,mixed> $body
     * @return array{0:int,1:array<string,mixed>|null} The status, and the
     *  response body if it was a JSON object.
     * @throws OAuthException
     */
    public function postJson(string $url, array $body): array
    {
        return $this->send(
            $this->requests->createRequest('POST', $url)
                ->withHeader('Accept', 'application/json')
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(
                    json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'
                ))
        );
    }

    /**
     * POST a form, as the token endpoint expects.
     *
     * @param array<string,string> $fields
     * @param array<string,string> $headers
     * @return array{0:int,1:array<string,mixed>|null}
     * @throws OAuthException
     */
    public function postForm(string $url, array $fields, array $headers = []): array
    {
        $request = $this->requests->createRequest('POST', $url)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->streams->createStream(
                http_build_query($fields, '', '&', PHP_QUERY_RFC1738)
            ));

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->send($request);
    }

    /**
     * @return array{0:int,1:array<string,mixed>|null}
     * @throws OAuthException
     */
    private function send(RequestInterface $request): array
    {
        try {
            $response = $this->http
                ->withHttpsOnly()
                ->withMaxBytes(self::MAX_BYTES)
                ->withMaxDuration(self::MAX_DURATION)
                ->sendRequest($request);
        } catch (OutboundRequestException $e) {
            throw new OAuthException($e->getMessage(), 0, $e);
        } catch (ClientExceptionInterface $e) {
            throw new OAuthException(
                'The sign-in server could not be reached.',
                0,
                $e
            );
        }

        try {
            $body = json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $body = null;
        }

        return [
            $response->getStatusCode(),
            is_array($body) && !array_is_list($body) ? $body : null,
        ];
    }
}
