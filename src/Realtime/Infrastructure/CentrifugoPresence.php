<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Closure;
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
 * Once it failed to answer, this instance does not ask it again for 30 seconds: one page may ask about every
 * computer of a person, and an event server that hangs would cost each question its full wait. Meanwhile,
 * nobody is present. The quiet lives in the object, so under PHP-FPM it lasts one request at most: the next
 * request asks again (and waits again, once, if the event server still hangs).
 */
final class CentrifugoPresence implements PresenceInterface
{
    /** How long a failed event server is left alone by this instance: longer than any request lasts. */
    public const QUIET_SECONDS = 30.0;

    /** Until when the event server is not asked, after it failed (seconds, on the clock). */
    private float $quietUntil = 0.0;

    /** @var Closure(): float the time in seconds */
    private Closure $clock;

    public function __construct(
        private HttpClientInterface $client,
        private LoggerInterface $logger,
        #[Inject('config.realtime.api_url')]
        private string $apiUrl,
        #[Inject('config.realtime.api_key')]
        private string $apiKey,
        private float $quietSeconds = self::QUIET_SECONDS,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? static fn (): float => microtime(true) : $clock(...);
    }

    #[Override]
    public function isPresent(Channel $channel): bool
    {
        if ($this->now() < $this->quietUntil) {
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
            $this->quietUntil = $this->now() + $this->quietSeconds;

            return false;
        }

        if (isset($answer['error'])) {
            $this->logger->warning('Realtime: the event server refused to say who is present.', [
                'code' => $answer['error']['code'] ?? null,
            ]);
            $this->quietUntil = $this->now() + $this->quietSeconds;

            return false;
        }

        $clients = $answer['result']['num_clients'] ?? null;

        return is_int($clients) && $clients > 0;
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
