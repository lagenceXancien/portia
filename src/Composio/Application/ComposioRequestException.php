<?php

declare(strict_types=1);

namespace Composio\Application;

use RuntimeException;
use Throwable;

/**
 * The status code is carried deliberately: a connection that has to be
 * authorized again (401/403) is a different outcome for the person than a
 * provider that is briefly unavailable (5xx) or a quota that is spent (429),
 * and only the caller knows which of them to surface.
 */
final class ComposioRequestException extends RuntimeException
{
    /**
     * Composio's own name for the failure, when it gave one — for example
     * `APIKey_InvalidAPIKey`. Observed on a live 401 response.
     */
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
        public readonly ?string $errorSlug = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }

    /**
     * The connected account no longer authorizes this call.
     *
     * A 401 whose slug names the platform key means this installation is
     * misconfigured, not that the person's own authorization lapsed. Telling
     * everyone to reconnect their mailbox because an operator pasted a bad
     * key would send the whole workspace chasing the wrong problem.
     */
    public function needsReauthorization(): bool
    {
        // The account was removed at Composio: seen live as ActionExecute_ConnectedAccountNotFound and
        // ConnectedAccount_ResourceNotFound (29/12). A 404 on anything else is another matter.
        if ($this->statusCode === 404 && stripos((string) $this->errorSlug, 'connectedaccount') !== false) {
            return true;
        }

        if ($this->statusCode !== 401 && $this->statusCode !== 403) {
            return false;
        }

        return !$this->isPlatformCredentialFailure();
    }

    /** This installation's own Composio key is missing, wrong or revoked. */
    public function isPlatformCredentialFailure(): bool
    {
        return $this->errorSlug !== null
            && str_starts_with(strtolower($this->errorSlug), 'apikey_');
    }

    public function isRateLimited(): bool
    {
        return $this->statusCode === 429;
    }
}
