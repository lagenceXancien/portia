<?php

declare(strict_types=1);

namespace Realtime\Application;

use InvalidArgumentException;
use Realtime\Domain\Subject;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

/**
 * The application's answer to the event server, which holds the connections and asks who may open one
 * and who may keep it. An authenticator that fails lets its exception through: the caller answers
 * "later", never "yes".
 */
final class ConnectionProxy
{
    /** Seconds before the event server asks again whether a connection may go on. */
    public const TTL = 900;

    public function __construct(private ServiceCollectionInterface $services)
    {
    }

    /** Null when nobody recognises the credentials. */
    public function connect(ConnectionAttempt $attempt, int $now): ?Connection
    {
        foreach ($this->authenticators() as $kind => $authenticator) {
            $grant = $authenticator->authenticate($attempt);
            if ($grant !== null) {
                return new Connection(
                    new Subject((string) $kind, $grant->identifier),
                    $grant->channels,
                    $now + self::TTL,
                );
            }
        }

        return null;
    }

    /** When the connection is asked about next, or null when it is over. */
    public function refresh(string $user, int $now): ?int
    {
        [$kind, $identifier] = explode(':', $user, 2) + ['', ''];

        try {
            $subject = new Subject($kind, $identifier);
        } catch (InvalidArgumentException) {
            return null;
        }

        foreach ($this->authenticators() as $name => $authenticator) {
            if ((string) $name === $subject->kind) {
                return $authenticator->mayContinue($subject->identifier) ? $now + self::TTL : null;
            }
        }

        return null;
    }

    /** @return iterable<array-key, ConnectionAuthenticatorInterface> */
    private function authenticators(): iterable
    {
        return $this->services->ofType(ConnectionAuthenticatorInterface::class);
    }
}
