<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\ValueObjects\ProtocolVersion;
use Mcp\Domain\ValueObjects\SessionId;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Where what was learned about a server is kept between requests: its
 * protocol revision on the connector, which every user shares, and each
 * user's session on their own connection.
 */
final class ProtocolMemory
{
    public function recall(ConnectionEntity $connection): ProtocolState
    {
        $connector = $connection->getConnector();

        return new ProtocolState(
            $connector->getProtocolEra(),
            $connector->getProtocolVersion()->value,
            $connection->getSessionId()->value
        );
    }

    public function remember(ConnectionEntity $connection, ProtocolState $state): void
    {
        try {
            $connection->getConnector()->recordProtocol($state->era, new ProtocolVersion($state->version));
            $connection->setSessionId(new SessionId($state->sessionId));
        } catch (InvalidValueException) {
            $connection->setSessionId(new SessionId());
        }
    }
}
