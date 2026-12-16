<?php

declare(strict_types=1);

namespace Realtime\Infrastructure\Centrifugo;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionProxy;
use Realtime\Domain\Disconnect;
use RoadRunner\Centrifugo\Payload\ConnectResponse;
use RoadRunner\Centrifugo\Payload\RefreshResponse;
use RoadRunner\Centrifugo\Request\Connect;
use RoadRunner\Centrifugo\Request\Invalid;
use RoadRunner\Centrifugo\Request\Refresh;
use RoadRunner\Centrifugo\Request\RequestInterface;
use Throwable;

/**
 * Answers what Centrifugo asks through RoadRunner: may this connection open, may it go on. Lives in a
 * long-running worker, so nothing read for one question is kept for the next.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) translates the event server's questions and answers into
 * the application's own: it names both sides
 */
final class ProxyRequestHandler
{
    /** Seconds a connection is left open when the database could not be reached to say whether it may go on. */
    public const GRACE = 60;

    /**
     * What MySQL answers when it is away or overwhelmed: too many connections, shutting down, too many
     * connections for one account, cannot be reached (by socket, by network), unknown host, gone away,
     * lost during the query, closed for inactivity. A database that refuses us (wrong password, missing
     * right, blocked host, a limit set on our own account: 1226, which may last an hour) is not away.
     */
    private const DATABASE_AWAY = [1040, 1053, 1203, 2002, 2003, 2005, 2006, 2013, 4031];

    public function __construct(
        private ConnectionProxy $proxy,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /** False when the worker must stop: RoadRunner starts a fresh one, with a fresh database connection. */
    public function handle(RequestInterface $request, int $now): bool
    {
        try {
            return $this->answer($request, $now);
        } finally {
            // A computer revoked a minute ago must not be read back from this worker's memory.
            $this->entityManager->clear();
        }
    }

    private function answer(RequestInterface $request, int $now): bool
    {
        if ($request instanceof Invalid) {
            // Nothing can be answered to a question that could not be read.
            $this->logger->error('Realtime: unreadable request from the event server.', [
                'failure' => $request->getException()::class,
            ]);
            return false;
        }

        if ($request instanceof Connect) {
            return $this->connect($request, $now);
        }

        if ($request instanceof Refresh) {
            return $this->refresh($request, $now);
        }

        // Subscriptions, publications and calls from a subscriber are not proxied: nothing asks for them.
        $request->error(400, 'unsupported');
        return true;
    }

    private function connect(Connect $request, int $now): bool
    {
        try {
            $connection = $this->proxy->connect(new ConnectionAttempt($request->headers), $now);
        } catch (Throwable $failure) {
            $this->failed('connect', $failure);
            $this->close($request, Disconnect::Unavailable);
            return false;
        }

        if ($connection === null) {
            $this->close($request, Disconnect::Refused);
            return true;
        }

        $request->respond(new ConnectResponse(
            user: $connection->subject->user(),
            expireAt: $connection->expiresAt,
            channels: $connection->channelNames(),
        ));
        return true;
    }

    private function refresh(Refresh $request, int $now): bool
    {
        try {
            $expiresAt = $this->proxy->refresh($request->user, $now);
        } catch (Throwable $failure) {
            // A database that is away is not a reason to cut everybody off: the question comes back
            // shortly. Any other failure would fail again at every question, and keep the connection
            // open for ever: it ends here.
            $this->failed('refresh', $failure);
            $away = $failure instanceof DriverException
                && in_array($failure->getCode(), self::DATABASE_AWAY, true);
            $request->respond(
                $away
                    ? new RefreshResponse(expireAt: $now + self::GRACE)
                    : new RefreshResponse(expired: true),
            );
            return false;
        }

        $request->respond(
            $expiresAt === null
                ? new RefreshResponse(expired: true)
                : new RefreshResponse(expireAt: $expiresAt),
        );
        return true;
    }

    private function close(Connect $request, Disconnect $why): void
    {
        $request->disconnect($why->value, strtolower($why->name));
    }

    private function failed(string $question, Throwable $failure): void
    {
        // Never the message: a database error quotes the query, and the query may hold the token.
        $this->logger->error('Realtime: the application could not answer the event server.', [
            'question' => $question,
            'failure' => $failure::class,
            'at' => basename($failure->getFile()) . ':' . $failure->getLine(),
        ]);
    }
}
