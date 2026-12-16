<?php

declare(strict_types=1);

use Easy\Http\ResponseEmitter\EmitterInterface;
use Laminas\Diactoros\ServerRequestFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Presentation\ServerRequestHandler;
use Psr\Container\NotFoundExceptionInterface;
use Realtime\Application\AfterCommitSignal;
use Shared\Infrastructure\Http\AfterResponse;
use Shared\Infrastructure\Persistence\ResponsePersistenceFinalizer;
use Shared\Infrastructure\Performance\PerformanceRecorder;

// Application start timestamp
define('APP_START', microtime(true));
$performanceStartedAt = hrtime(true);

/** @var ContainerInterface $container */
$container = include __DIR__ . '/../bootstrap/app.php';

/** @var ServerRequestHandler $handler */
$handler = $container->get(ServerRequestHandler::class);

/**
 * A server request captured from global PHP variables
 * @var ServerRequestInterface $request
 */
$request = ServerRequestFactory::fromGlobals(cookies: $_COOKIE);

// Handlers do not flush: what they signal to subscribers waits for the
// outcome of the request.
/** @var AfterCommitSignal $signals */
$signals = $container->get(AfterCommitSignal::class);
$signals->hold();

/** @var ResponseInterface $response */
$response = $handler->handle($request);

try {
    $response = $container
        ->get(ResponsePersistenceFinalizer::class)
        ->finalize($response, $request);
} catch (NotFoundExceptionInterface) {
    // Database-less installation requests have no unit of work to finalize.
}

/** @var EmitterInterface $emitter */
$emitter = $container->get(EmitterInterface::class);

$container->get(PerformanceRecorder::class)->recordRequest(
    PerformanceRecorder::elapsedMilliseconds($performanceStartedAt),
    [
        'method' => $request->getMethod(),
        'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
        'status' => $response->getStatusCode(),
    ],
);

// The response is emitted only after persistence has succeeded or has been
// explicitly discarded.
$emitter->emit($response);

// Subscribers are told once the changes are in the database, never before
// and never for changes that were discarded. Whoever made the request does not
// wait for the event server: their response is closed first.
$signals->settle(
    $response->getStatusCode(),
    function_exists('fastcgi_finish_request') ? fastcgi_finish_request(...) : null,
);

// Long work that answered at once (meetings) ends here, the page released.
// It comes after the signals: they take a second at most, it may take minutes.
$container->get(AfterResponse::class)->run();
