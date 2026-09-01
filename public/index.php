<?php

declare(strict_types=1);

use Easy\Http\ResponseEmitter\EmitterInterface;
use Laminas\Diactoros\ServerRequestFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Presentation\ServerRequestHandler;
use Psr\Container\NotFoundExceptionInterface;
use Shared\Infrastructure\Persistence\ResponsePersistenceFinalizer;

// Application start timestamp
define('APP_START', microtime(true));

/** @var ContainerInterface $container */
$container = include __DIR__ . '/../bootstrap/app.php';

/** @var ServerRequestHandler $handler */
$handler = $container->get(ServerRequestHandler::class);

/**
 * A server request captured from global PHP variables
 * @var ServerRequestInterface $request
 */
$request = ServerRequestFactory::fromGlobals(cookies: $_COOKIE);

/** @var ResponseInterface $response */
$response = $handler->handle($request);

try {
    $response = $container
        ->get(ResponsePersistenceFinalizer::class)
        ->finalize($response);
} catch (NotFoundExceptionInterface) {
    // Database-less installation requests have no unit of work to finalize.
}

/** @var EmitterInterface $emitter */
$emitter = $container->get(EmitterInterface::class);

// The response is emitted only after persistence has succeeded or has been
// explicitly discarded.
$emitter->emit($response);
