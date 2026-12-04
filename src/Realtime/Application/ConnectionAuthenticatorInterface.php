<?php

declare(strict_types=1);

namespace Realtime\Application;

/**
 * One way of being let in the event server: a paired computer with its token, a browser with its
 * session. Registered in the service collection under the kind of subscriber it lets in.
 *
 * The subscriber never chooses its channels: the authenticator does, from what the application knows.
 */
interface ConnectionAuthenticatorInterface
{
    /** Null when these credentials are not of this kind or are not valid: another authenticator may know them. */
    public function authenticate(ConnectionAttempt $attempt): ?Grant;

    /** Asked every few minutes for each open connection: false closes it. */
    public function mayContinue(string $identifier): bool;
}
