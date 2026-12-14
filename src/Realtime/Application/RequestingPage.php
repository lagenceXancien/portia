<?php

declare(strict_types=1);

namespace Realtime\Application;

/**
 * Whether the page that sent this request listens on the event server, as that page says (PR 8 lot 5b, review of
 * 14/12). Presence only says that some page of the person listens: a turn sent by an API key, an automation or a tab
 * that does not listen would then park on work nobody can wake it from. Only the page itself knows.
 *
 * Request-scoped: the request handler that reads the page's word sets it, whoever needs it during that request reads
 * it. Nothing is stored, so a later request (a regenerate from another tab) never inherits it. It is the page's own
 * claim: it can only make that page's own turns wait for a ring, never reach anything else.
 */
final class RequestingPage
{
    private bool $listens = false;

    /** The page that sent this request said it listens. */
    public function saysItListens(): void
    {
        $this->listens = true;
    }

    public function listens(): bool
    {
        return $this->listens;
    }
}
