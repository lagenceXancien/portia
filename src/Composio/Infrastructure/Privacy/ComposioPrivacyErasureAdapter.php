<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Privacy;

use Composio\Application\ComposioRequestException;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioAccounts;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;

/**
 * Revokes a person's Composio connections when their account is erased.
 *
 * Avatawork stores no Composio credential, which is what makes Composio a
 * subprocessor rather than a vault: deleting our own rows would leave the
 * mailbox or repository still authorized on their side, for an account that
 * no longer exists here. The revocation has to be asked for.
 *
 * Runs before the database step deletes the local rows, so a failed
 * revocation leaves them in place and a retry still knows what to revoke.
 */
final class ComposioPrivacyErasureAdapter implements ExternalPrivacyErasureAdapterInterface
{
    public function __construct(
        private ComposioAccounts $accounts,
        private ComposioConnectionRepositoryInterface $connections,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function systemKey(): string
    {
        return 'composio';
    }

    /**
     * Without a configured key there is no Composio account to revoke, and
     * nothing to wait for: erasure proceeds.
     */
    public function isReady(): bool
    {
        return $this->accounts->isConfigured();
    }

    /** @param string $subjectReference the subject's canonical UUID */
    public function erase(string $subjectReference): void
    {
        try {
            $userId = new Id($subjectReference);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                'The erasure subject reference is not a user id.',
                previous: $exception,
            );
        }

        foreach ($this->connections->listForSubject($userId) as $connection) {
            $accountId = $connection->getConnectedAccountId();

            // A connection abandoned mid-authorization never produced an
            // account: there is nothing on Composio's side to revoke.
            if ($accountId === null) {
                continue;
            }

            $this->revoke($accountId, $connection->getToolkit());
        }
    }

    private function revoke(string $accountId, string $toolkit): void
    {
        try {
            // Already-gone is accepted inside revoke(): erasure is retried,
            // and a second pass after a partial run has nothing left to do.
            $this->accounts->revoke($accountId);
        } catch (ComposioRequestException $exception) {
            $this->logger?->error('Composio connection revocation failed.', [
                'toolkit' => $toolkit,
                'status' => $exception->statusCode,
                'exception' => $exception,
            ]);

            // Deliberately fatal for this step. Reporting an account as erased
            // while a credential stays live at a subprocessor is the failure
            // this adapter exists to prevent; the step is retried instead.
            throw new RuntimeException(
                'A Composio connection could not be revoked.',
                previous: $exception,
            );
        }
    }
}
