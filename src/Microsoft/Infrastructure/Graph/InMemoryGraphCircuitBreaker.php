<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Microsoft\Application\Graph\GraphCircuitBreakerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;

final class InMemoryGraphCircuitBreaker implements GraphCircuitBreakerInterface
{
    /** @var array<string, array{failures:int,opened_at:int|null}> */
    private array $partitions = [];

    public function __construct(
        private int $failureThreshold = 3,
        private int $openSeconds = 30,
    ) {
    }

    public function assertClosed(GraphSecurityContext $context): void
    {
        $key = $context->circuitPartition();
        $state = $this->partitions[$key] ?? ['failures' => 0, 'opened_at' => null];
        if ($state['opened_at'] === null) {
            return;
        }
        if (time() - $state['opened_at'] >= $this->openSeconds) {
            $this->partitions[$key] = ['failures' => $this->failureThreshold - 1, 'opened_at' => null];
            return;
        }
        throw new GraphClientException('GRAPH_CIRCUIT_OPEN', 'Microsoft Graph is temporarily unavailable.');
    }

    public function recordSuccess(GraphSecurityContext $context): void
    {
        unset($this->partitions[$context->circuitPartition()]);
    }

    public function recordFailure(GraphSecurityContext $context): void
    {
        $key = $context->circuitPartition();
        $state = $this->partitions[$key] ?? ['failures' => 0, 'opened_at' => null];
        $state['failures']++;
        if ($state['failures'] >= $this->failureThreshold) {
            $state['opened_at'] = time();
        }
        $this->partitions[$key] = $state;
    }
}
