<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\Grant;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use RuntimeException;

/** Lets in the bearers of the tokens it was given; the test revokes or breaks it at will. */
final class RealtimeTokenAuthenticator implements ConnectionAuthenticatorInterface
{
    /** @var list<string> */
    public array $revoked = [];

    public bool $broken = false;

    /** True: the database cannot be reached, which is not the same as an authenticator that fails. */
    public bool $databaseAway = false;

    /** @var list<string> */
    public array $asked = [];

    /** @var list<Channel> What everyone it lets in hears besides their own channel. */
    public array $alsoHeard = [];

    /** @param array<string, string> $tokens Token => identifier */
    public function __construct(private array $tokens, private ChannelNamespace $namespace)
    {
    }

    public function authenticate(ConnectionAttempt $attempt): ?Grant
    {
        $this->fail((string) $attempt->bearerToken());
        $identifier = $this->tokens[$attempt->bearerToken() ?? ''] ?? null;

        return $identifier === null
            ? null
            : new Grant($identifier, new Channel($this->namespace, $identifier), ...$this->alsoHeard);
    }

    public function mayContinue(string $identifier): bool
    {
        $this->fail($identifier);
        $this->asked[] = $identifier;

        return in_array($identifier, $this->tokens, true) && !in_array($identifier, $this->revoked, true);
    }

    /** Fails the way a database does: its message quotes what was looked for. */
    private function fail(string $lookedFor): void
    {
        $message = "SQLSTATE[HY000] [2002] Connection refused (WHERE t = '$lookedFor')";
        if ($this->databaseAway) {
            throw new ConnectionException(new DriverException($message, 'HY000', 2002), null);
        }

        if ($this->broken) {
            throw new RuntimeException($message);
        }
    }
}
