<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

use Ai\Domain\Exceptions\ApiException;
use Easy\Container\Attributes\Inject;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

use function safe_json_encode;

/**
 * The one door to kie.ai's text models. Our Anthropic, OpenAI and xAI services
 * build their request as usual; it leaves here, renamed for kie.ai. Any
 * refusal throws before a word is read, so OpenRouter can take the turn over.
 */
class TextTransport
{
    private const BASE_URL = 'https://api.kie.ai/';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        #[Inject('option.kie.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.kie.is_first')]
        private mixed $isFirst = null,
    ) {
    }

    public function isConfigured(): bool
    {
        // The admin's switch decides who goes first; off or no key: the official providers.
        return filter_var($this->isFirst, FILTER_VALIDATE_BOOLEAN) && trim((string) $this->apiKey) !== '';
    }

    /** @param string $path e.g. claude/v1/messages */
    public function send(string $path, array $body): ResponseInterface
    {
        $model = TextModels::find((string) ($body['model'] ?? ''));
        if ($model === null) {
            throw new ApiException('kie.ai does not serve this model.');
        }
        $body['model'] = $model['kie'];
        if ($model['api'] === 'anthropic' && isset($body['thinking'])) {
            $body['thinkingFlag'] = ($body['thinking']['type'] ?? 'disabled') !== 'disabled';
        }

        $req = $this->requestFactory->createRequest('POST', self::BASE_URL . $path)
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream(safe_json_encode($body)));

        $resp = $this->client->sendRequest($req);
        if ($resp->getStatusCode() !== 200) {
            throw new ApiException(sprintf('kie.ai refused the request (HTTP %d).', $resp->getStatusCode()));
        }

        // kie.ai answers some failures with HTTP 200 and a JSON body, even to a streamed request.
        if (!str_contains(strtolower($resp->getHeaderLine('Content-Type')), 'event-stream')) {
            $contents = $resp->getBody()->getContents();
            $json = json_decode($contents);
            if (!is_object($json) || isset($json->error) || (isset($json->code) && (int) $json->code !== 200)) {
                throw new ApiException(sprintf('kie.ai refused the request (%s).', (string) ($json->code ?? $json->error->type ?? 'unreadable')));
            }
            $resp = $resp->withBody($this->streamFactory->createStream($contents));
        }

        return $resp;
    }
}
