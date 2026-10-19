<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Closure;
use Throwable;

final class ProviderCircuitBreaker
{
    /** @var array<string,array{failures:int,openUntil:int}> */
    private array $states = [];
    private Closure $clock;

    public function __construct(
        private int $failureThreshold = 3,
        private int $cooldownSeconds = 60,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    public function execute(string $provider, callable $operation): mixed
    {
        $now = ($this->clock)();
        $state = $this->states[$provider] ?? ['failures' => 0, 'openUntil' => 0];
        if ($state['openUntil'] > $now) {
            throw new ProviderCircuitOpenException('Watch provider circuit is open.');
        }

        try {
            $result = $operation();
            $this->states[$provider] = ['failures' => 0, 'openUntil' => 0];
            return $result;
        } catch (Throwable $error) {
            ++$state['failures'];
            $state['openUntil'] = $state['failures'] >= $this->failureThreshold
                ? $now + $this->cooldownSeconds
                : 0;
            $this->states[$provider] = $state;
            throw $error;
        }
    }

    /** @return array{failures:int,openUntil:int} */
    public function state(string $provider): array
    {
        return $this->states[$provider] ?? ['failures' => 0, 'openUntil' => 0];
    }
}
