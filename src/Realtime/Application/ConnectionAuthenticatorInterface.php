<?php

declare(strict_types=1);

namespace Realtime\Application;

/**
 * One way of being let in the event server: a paired computer with its token, a browser with its
 * session. Registered in the service collection under the kind of subscriber it lets in.
 *
 * The subscriber never chooses its channels: the authenticator does, from what the application knows.
 * Nothing checks its choice: it grants only channels this subscriber is entitled to. They are fixed for
 * the life of the connection, so whoever changes what a subscriber may hear calls
 * SignalInterface::disconnect(): the subscriber comes back and is granted anew.
 *
 * An exception means the application could not answer (the database is away): the connection is told
 * to retry and the worker is replaced. Credentials that are malformed or unknown are a "no", never an
 * exception.
 */
interface ConnectionAuthenticatorInterface
{
    /** Null when these credentials are not of this kind or are not valid: another authenticator may know them. */
    public function authenticate(ConnectionAttempt $attempt): ?Grant;

    /**
     * Asked every few minutes for each open connection: false closes it. It says whether the subscriber
     * may stay, not what it hears.
     */
    public function mayContinue(string $identifier): bool;
}
