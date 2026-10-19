<?php

declare(strict_types=1);

namespace Mcp\Application;

use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Infrastructure\Sync\SyncResult;

/**
 * The outcome of connecting: either connected, with its tools listed, or
 * the address of the sign-in page the user must visit first.
 */
final class ConnectResult
{
    private function __construct(
        public readonly ConnectionEntity $connection,
        public readonly ?string $authorizationUrl,
        public readonly ?SyncResult $sync,
    ) {
    }

    public static function connected(ConnectionEntity $connection, SyncResult $sync): self
    {
        return new self($connection, null, $sync);
    }

    public static function signIn(ConnectionEntity $connection, string $authorizationUrl): self
    {
        return new self($connection, $authorizationUrl, null);
    }

    public function needsSignIn(): bool
    {
        return $this->authorizationUrl !== null;
    }
}
