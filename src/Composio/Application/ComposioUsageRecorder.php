<?php

declare(strict_types=1);

namespace Composio\Application;

use Composio\Domain\Entities\ComposioExecutionEntity;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Counts what Composio actually does, and refuses past a daily ceiling.
 *
 * The ceiling exists because the credit rate starts at zero: nothing else
 * stands between one conversation and a month of Composio quota. A single
 * message can ask for up to forty actions — five calls a turn, eight turns —
 * so an unattended loop is not a hypothetical.
 */
final class ComposioUsageRecorder
{
    /** Zero, or no value at all, means no ceiling. */
    private const NO_LIMIT = 0;

    public function __construct(
        private ComposioExecutionRepositoryInterface $executions,
        private EntityManagerInterface $entityManager,
        /**
         * Typed loosely on purpose. A number cleared in the administration
         * form comes back from the option store as an empty string, which an
         * `?int` parameter rejects outright — and this service is built while
         * a chat message is being answered, so that rejection would surface
         * as a failed answer rather than as a missing ceiling.
         */
        #[Inject('option.composio.daily_limit')]
        private null|int|string $dailyLimit = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function limit(): int
    {
        return max(self::NO_LIMIT, (int) $this->dailyLimit);
    }

    /**
     * Whether this workspace may run one more action today.
     *
     * Read once per message rather than once per call: it guards a budget,
     * not a boundary, and a message that slips a few actions over the line
     * costs far less than a query on every single call.
     */
    public function allows(WorkspaceEntity $workspace): bool
    {
        $limit = $this->limit();

        if ($limit === self::NO_LIMIT) {
            return true;
        }

        try {
            return $this->executions->countSince($workspace->getId(), $this->startOfDay()) < $limit;
        } catch (Throwable $exception) {
            // A counter that cannot be read must not silently remove the
            // ceiling: the whole point is that nobody is watching.
            $this->logger?->error('Composio usage could not be counted.', [
                'exception' => $exception,
            ]);

            return false;
        }
    }

    /**
     * Never lets bookkeeping cost an answer: the action has already run, and
     * failing to write the row down would only make it disappear twice.
     */
    public function record(
        WorkspaceEntity $workspace,
        ?UserEntity $user,
        string $toolkit,
        string $action,
        bool $succeeded,
        int $durationMs,
    ): void {
        try {
            $this->executions->add(new ComposioExecutionEntity(
                $workspace,
                $user,
                $toolkit,
                $action,
                $succeeded,
                $durationMs,
            ));
            $this->entityManager->flush();
        } catch (Throwable $exception) {
            $this->logger?->error('Composio execution could not be recorded.', [
                'toolkit' => $toolkit,
                'action' => $action,
                'exception' => $exception,
            ]);
        }
    }

    private function startOfDay(): DateTimeImmutable
    {
        return (new DateTimeImmutable('today'));
    }
}
