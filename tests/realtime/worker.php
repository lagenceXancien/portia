<?php

/**
 * The realtime worker of the bench: bin/realtime-worker.php, plus one authenticator that exists nowhere
 * else. It lets in whoever shows "Bearer bench-<name>", on the channel device:<name>, and stops whoever
 * is named in var/realtime-bench-revoked. docker-compose.bench-worker.yml puts it in the place of the
 * real worker; no image holds it (tests/ is not copied).
 */

declare(strict_types=1);

use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\Grant;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Infrastructure\Centrifugo\ProxyRequestHandler;
use RoadRunner\Centrifugo\CentrifugoWorker;
use RoadRunner\Centrifugo\Request\RequestFactory;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Spiral\RoadRunner\Worker;

ini_set('display_errors', 'stderr');

// RoadRunner starts its workers from the root of the application.
$root = (string) getcwd();
$container = require $root . '/bootstrap/app.php';

$container->get(ServiceCollectionInterface::class)->add(
    'device',
    new class ($root . '/var/realtime-bench-revoked') implements ConnectionAuthenticatorInterface {
        public function __construct(private string $revoked)
        {
        }

        public function authenticate(ConnectionAttempt $attempt): ?Grant
        {
            $token = $attempt->bearerToken() ?? '';
            if (preg_match('/\Abench-([A-Za-z0-9_-]{1,58})\z/', $token, $found) !== 1) {
                return null;
            }

            return new Grant($found[1], new Channel(ChannelNamespace::Device, $found[1]));
        }

        public function mayContinue(string $identifier): bool
        {
            $revoked = is_file($this->revoked) ? file($this->revoked, FILE_IGNORE_NEW_LINES) : [];

            return !in_array($identifier, $revoked ?: [], true);
        }
    },
    ConnectionAuthenticatorInterface::class,
);

/** @var ProxyRequestHandler $handler */
$handler = $container->get(ProxyRequestHandler::class);

$worker = Worker::create();
$centrifugo = new CentrifugoWorker($worker, new RequestFactory($worker));

while ($request = $centrifugo->waitRequest()) {
    if (!$handler->handle($request, time())) {
        break;
    }
}
