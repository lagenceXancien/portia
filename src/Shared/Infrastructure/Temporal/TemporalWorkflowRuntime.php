<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Temporal;

use React\Promise\PromiseInterface;
use Temporal\Activity\ActivityOptionsInterface;
use Temporal\Workflow;

/**
 * Keeps Temporal facade calls behind injectable, replay-safe callables.
 */
final class TemporalWorkflowRuntime
{
    /** @var callable(string, ActivityOptionsInterface): object */
    private $activityStubFactory;

    /** @var callable(int): PromiseInterface */
    private $timerFactory;

    /**
     * @param null|callable(string, ActivityOptionsInterface): object $activityStubFactory
     * @param null|callable(int): PromiseInterface $timerFactory
     */
    public function __construct(
        ?callable $activityStubFactory = null,
        ?callable $timerFactory = null,
    ) {
        $this->activityStubFactory = $activityStubFactory
            ?? [Workflow::class, 'newActivityStub'];
        $this->timerFactory = $timerFactory ?? [Workflow::class, 'timer'];
    }

    public function activityStub(
        string $activityInterface,
        ActivityOptionsInterface $options,
    ): object {
        return ($this->activityStubFactory)($activityInterface, $options);
    }

    public function timer(int $seconds): PromiseInterface
    {
        return ($this->timerFactory)($seconds);
    }
}
