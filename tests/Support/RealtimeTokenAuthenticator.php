<?php

declare(strict_types=1);

namespace Tests\Support;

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

    /** @var list<string> */
    public array $asked = [];

    /** @param array<string, string> $tokens Token => identifier */
    public function __construct(private array $tokens, private ChannelNamespace $namespace)
    {
    }

    public function authenticate(ConnectionAttempt $attempt): ?Grant
    {
        $this->fail();
        $identifier = $this->tokens[$attempt->bearerToken() ?? ''] ?? null;

        return $identifier === null
            ? null
            : new Grant($identifier, new Channel($this->namespace, $identifier));
    }

    public function mayContinue(string $identifier): bool
    {
        $this->fail();
        $this->asked[] = $identifier;

        return in_array($identifier, $this->tokens, true) && !in_array($identifier, $this->revoked, true);
    }

    private function fail(): void
    {
        if ($this->broken) {
            throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused');
        }
    }
}
