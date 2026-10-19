<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Application\Commands\CountLibraryItemsCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\PrivateSessionId;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;

/**
 * Private mode for the current request.
 *
 * Activated by PrivateModeMiddleware from the `X-Private-Mode` header (or the
 * `private_mode` cookie on page loads). One shared instance per request, so
 * whatever the middleware sets here is what the handlers read.
 *
 * Three states:
 *   - inactive: normal request, nothing is temporary.
 *   - on, no session: the browser turned the mode on but has not written
 *     anything yet (the session is minted lazily, so a quick on/off leaves no
 *     trace). Lists are empty; nothing is reachable that is temporary.
 *   - on, with a session: items created are temporary and tagged with it.
 */
class PrivateModeContext
{
    private bool $active = false;
    private ?PrivateSessionId $session = null;
    private bool $suspended = false;

    public function __construct(
        #[Inject('option.features.private_mode.retention_days')]
        private ?int $retentionDays = null,
    ) {}

    public function activate(?PrivateSessionId $session = null): void
    {
        $this->active = true;
        $this->session = $session;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * The session the request belongs to, if any. Stays readable while
     * suspended: suspension only stops new items from becoming temporary, it
     * does not change what the request may see.
     */
    public function getSession(): ?PrivateSessionId
    {
        return $this->active ? $this->session : null;
    }

    /**
     * Stops items created from here on from becoming temporary. Used when a
     * private-mode request continues a permanent conversation: what the chat's
     * tools make belongs to that chat and has to outlive the session.
     */
    public function suspend(): void
    {
        $this->suspended = true;
    }

    /**
     * Makes a newly created item temporary when private mode is on. Called by
     * every command handler that creates a library item, just before it is
     * added to the repository.
     */
    public function apply(AbstractLibraryItemEntity $item): void
    {
        if (!$this->active || $this->suspended || $item->isTemporary()) {
            return;
        }

        // The browser mints the session before its first write, so this is a
        // fallback: the item is still temporary, just not listed anywhere.
        $this->session ??= PrivateSessionId::generate();

        $item->markTemporary($this->getExpiry(), $this->session);
    }

    /**
     * Narrows a user-facing listing to what private mode may show: in private
     * mode only the current session's items (none before the first write),
     * otherwise the listing is left as it is and keeps excluding temporary
     * items.
     */
    public function scope(CountLibraryItemsCommand $cmd): void
    {
        if (!$this->active) {
            return;
        }

        $cmd->privateSession = $this->session ?? new PrivateSessionId();
    }

    public function getRetentionDays(): int
    {
        return max(1, (int) $this->retentionDays);
    }

    private function getExpiry(): DateTimeImmutable
    {
        return new DateTimeImmutable("+{$this->getRetentionDays()} days");
    }
}
