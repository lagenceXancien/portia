<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Easy\Container\Attributes\Inject;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * kie.ai, tried before fal for the models whose card says how (06/12).
 * Its API answers HTTP 200 even on failure: the verdict is the body's "code".
 */
class Client
{
    private const BASE_URL = 'https://api.kie.ai/api/v1/';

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

    /** @return string The kie task id. */
    public function createTask(string $model, array $input, ?string $callbackUrl = null): string
    {
        $body = ['model' => $model, 'input' => (object) $input];
        if ($callbackUrl !== null) {
            $body['callBackUrl'] = $callbackUrl;
        }

        $data = $this->call('POST', 'jobs/createTask', $body);
        $taskId = $data->taskId ?? null;
        if (!is_string($taskId) || $taskId === '') {
            throw new ApiException('kie.ai returned no task id.');
        }

        return $taskId;
    }

    /** The task as kie.ai describes it: state, resultJson, failCode, failMsg… */
    public function recordInfo(string $taskId): object
    {
        $data = $this->call('GET', 'jobs/recordInfo?' . http_build_query(['taskId' => $taskId]));
        if (!is_object($data)) {
            throw new ApiException('kie.ai returned an unreadable task.');
        }

        return $data;
    }

    private function call(string $method, string $path, ?array $body = null): mixed
    {
        $req = $this->requestFactory->createRequest($method, self::BASE_URL . $path)
            ->withHeader('Authorization', 'Bearer ' . trim((string) $this->apiKey))
            ->withHeader('Accept', 'application/json');
        if ($body !== null) {
            $req = $req->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        }

        $resp = $this->client->sendRequest($req);
        $json = json_decode(ProviderResponseReader::read($resp));
        $code = (int) ($json->code ?? $resp->getStatusCode());
        if ($resp->getStatusCode() >= 300 || !is_object($json) || $code !== 200) {
            throw new KieException(
                sprintf('kie.ai refused the call (%d).', $code),
                $code,
            );
        }

        return $json->data ?? null;
    }
}
