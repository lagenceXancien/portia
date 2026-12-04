<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Easy\Container\Attributes\Inject;
use Override;
use Psr\Log\LoggerInterface;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\Disconnect;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * The only place of the application that talks to Centrifugo's server API. That API listens on an
 * internal port only and is never routed from outside.
 */
final class CentrifugoSignal implements SignalInterface
{
    /** Seconds the application waits for the event server, connection included. */
    public const TIMEOUT = 0.5;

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
    public function ring(Channel $channel, SignalKind $kind): bool
    {
        return $this->call('publish', [
            'channel' => $channel->name(),
            'data' => ['t' => $kind->value],
        ]);
    }

    #[Override]
    public function disconnect(Subject $subject): bool
    {
        return $this->call('disconnect', [
            'user' => $subject->user(),
            'disconnect' => [
                'code' => Disconnect::Refused->value,
                'reason' => strtolower(Disconnect::Refused->name),
            ],
        ]);
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, array $body): bool
    {
        try {
            $answer = $this->client->request('POST', rtrim($this->apiUrl, '/') . '/' . $method, [
                'headers' => ['X-API-Key' => $this->apiKey],
                'json' => $body,
                'timeout' => self::TIMEOUT,
                'max_duration' => self::TIMEOUT,
                // The key never follows a redirect, nor a proxy set for the calls that leave the machine.
                'max_redirects' => 0,
                'no_proxy' => '*',
            ])->toArray();
        } catch (Throwable $failure) {
            // Lost on purpose: what the signal announced is in the database, and the subscriber's
            // periodic check finds it.
            $this->logger->warning('Realtime: the event server did not take a signal.', [
                'method' => $method,
                'failure' => $failure::class,
            ]);
            return false;
        }

        if (isset($answer['error'])) {
            $this->logger->warning('Realtime: the event server refused a signal.', [
                'method' => $method,
                'code' => $answer['error']['code'] ?? null,
            ]);
            return false;
        }

        return true;
    }
}
