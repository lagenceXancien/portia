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
 *
 * Once it failed to answer, it is not asked again for a while: one page may ask about every computer of a
 * person, and an event server that hangs would cost each question its full wait. Meanwhile, nobody is present.
 */
final class CentrifugoPresence implements PresenceInterface
{
    /** How long a failed event server is left alone: longer than any request that asks about presence. */
    public const QUIET_SECONDS = 30.0;

    /** Until when the event server is not asked, after it failed (a microtime). */
    private float $quietUntil = 0.0;

    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Inject('config.realtime.api_url')]
        private string $apiUrl,
        #[Inject('config.realtime.api_key')]
        private string $apiKey,
        private float $quietSeconds = self::QUIET_SECONDS,
    ) {
    }

    #[Override]
    public function isPresent(Channel $channel): bool
    {
        if (microtime(true) < $this->quietUntil) {
            return false;
        }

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
            $this->quietUntil = microtime(true) + $this->quietSeconds;

            return false;
        }

        if (isset($answer['error'])) {
            $this->logger->warning('Realtime: the event server refused to say who is present.', [
                'code' => $answer['error']['code'] ?? null,
            ]);
            $this->quietUntil = microtime(true) + $this->quietSeconds;

            return false;
        }

        $clients = $answer['result']['num_clients'] ?? null;

        return is_int($clients) && $clients > 0;
    }
}
