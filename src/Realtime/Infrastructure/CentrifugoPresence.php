<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Easy\Container\Attributes\Inject;
use Override;
use Psr\Log\LoggerInterface;
use Realtime\Application\PresenceInterface;
use Realtime\Domain\Channel;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Asks Centrifugo's server API how many connections hear a channel (presence_stats). The namespace must
 * have presence turned on in deploy/realtime/centrifugo.json, or Centrifugo answers "not available".
 */
final class CentrifugoPresence implements PresenceInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Inject('config.realtime.api_url')]
        private string $apiUrl,
        #[Inject('config.realtime.api_key')]
        private string $apiKey,
    ) {
    }

    #[Override]
    public function isPresent(Channel $channel): bool
    {
        try {
            $answer = $this->client->request('POST', rtrim($this->apiUrl, '/') . '/presence_stats', [
                'headers' => ['X-API-Key' => $this->apiKey],
                'json' => ['channel' => $channel->name()],
                'timeout' => CentrifugoSignal::TIMEOUT,
                'max_duration' => CentrifugoSignal::TIMEOUT,
                // The key never follows a redirect, nor a proxy set for the calls that leave the machine.
                'max_redirects' => 0,
                'no_proxy' => '*',
            ])->toArray();
        } catch (Throwable $failure) {
            $this->logger->warning('Realtime: the event server did not say who is present.', [
                'failure' => $failure::class,
            ]);
            return false;
        }

        if (isset($answer['error'])) {
            $this->logger->warning('Realtime: the event server refused to say who is present.', [
                'code' => $answer['error']['code'] ?? null,
            ]);
            return false;
        }

        $clients = $answer['result']['num_clients'] ?? null;

        return is_int($clients) && $clients > 0;
    }
}
