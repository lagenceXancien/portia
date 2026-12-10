<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Easy\Container\Attributes\Inject;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Mcp\Infrastructure\Sync\ToolSynchroniser;
use Presentation\Services\ConnectorHealthService;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Throwable;

/**
 * Keeps connections' tool lists current, a few connections per cron run.
 *
 * Each connection carries its own due time: set from the server's freshness
 * hint (or six hours) after a refresh, and pushed back further after each
 * failure, so a server that is down is asked less and less often.
 *
 * This also keeps sign-ins alive. Listing tools goes through the same
 * credential path as a tool call, which refreshes an expiring access token;
 * so a refresh token is exercised every few hours even for a member who has
 * not chatted in weeks, and does not lapse on servers that expire idle ones.
 * A refresh the server refuses signs the connection out, and the member sees
 * "sign in again" on the connector page rather than a failure mid-chat.
 */
final class RefreshConnectorTools
{
    /** Connections refreshed per run. */
    private const MAX_PER_RUN = 10;

    /**
     * Seconds after which no further refresh is started. Every refresh is a
     * request to a third-party server; a run must not still be going when
     * the next one starts.
     */
    private const TIME_BUDGET = 40;

    /**
     * Seconds a picked connection is set aside for, so an overlapping run
     * does not pick it too. A refresh reschedules it properly.
     */
    private const CLAIM = 15 * 60;

    public function __construct(
        private readonly ConnectionRepositoryInterface $connections,
        private readonly ToolSynchroniser $synchroniser,
        private readonly LoggerInterface $logger,

        #[Inject('option.features.tools.connectors.is_enabled')]
        private readonly ?bool $isEnabled = null,
        private readonly ?ConnectorHealthService $health = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        if (!$this->isEnabled) {
            return;
        }

        $started = microtime(true);
        $batch = $this->claim();

        foreach ($batch as $connection) {
            if (microtime(true) - $started > self::TIME_BUDGET) {
                // The rest come round again once their claim lapses.
                break;
            }

            $this->refresh($connection);
        }
    }

    /**
     * @return list<ConnectionEntity>
     */
    private function claim(): array
    {
        $batch = iterator_to_array(
            $this->connections
                ->filterByRefreshDue()
                ->setMaxResults(new MaxResults(self::MAX_PER_RUN)),
            false
        );

        foreach ($batch as $connection) {
            $connection->scheduleRefresh(self::CLAIM);
        }

        if ($batch !== []) {
            $this->connections->flush();
        }

        return $batch;
    }

    private function refresh(ConnectionEntity $connection): void
    {
        try {
            $this->synchroniser->sync($connection);
            $this->health?->onMcpHealthy($connection);
        } catch (SignInRequiredException | SyncFailedException $error) {
            // Recorded on the connection: signed out, or backed off.
            try {
                $this->health?->onMcpFailure($connection, $error->getMessage());
            } catch (Throwable) {
                // Never break the cron loop on alert write errors.
            }
        } catch (Throwable $th) {
            $this->logger->error(sprintf(
                'Refreshing the tools of connection %s failed: %s',
                $connection->getId()->getValue()->toString(),
                $th->getMessage()
            ));

            try {
                $connection->recordFailedSync();
                $this->connections->flush();
                $this->health?->onMcpFailure($connection, $th->getMessage());
            } catch (Throwable) {
                // The claim still keeps it from being retried at once.
            }
        }
    }
}
