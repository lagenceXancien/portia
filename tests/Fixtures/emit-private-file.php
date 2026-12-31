<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server (ChunkedSapiEmitterServerTest): sends the
 * file EMIT_FILE as a library download through the emitter named by
 * ?emitter=chunked|vendor, then appends the emitter's memory to EMIT_LOG.
 * With ?part, sends a 206 byte range through the chunked emitter instead;
 * with ?missing, a bare 404.
 */

chdir(dirname(__DIR__, 2));
require 'bootstrap/autoload.php';

ini_set('memory_limit', '1G');

$emitter = ($_GET['emitter'] ?? '') === 'vendor'
    ? new Easy\Emitter\SapiEmitter()
    : new Shared\Infrastructure\Http\ChunkedSapiEmitter();

if (isset($_GET['missing'])) {
    // A status with no header to carry it: only the status line sends it.
    (new Shared\Infrastructure\Http\ChunkedSapiEmitter())->emit(new Laminas\Diactoros\Response('php://memory', 404));

    return;
}

if (isset($_GET['part'])) {
    // A byte range, as a public video asset answers it.
    $part = new Laminas\Diactoros\Stream('php://temp', 'wb+');
    $part->write('0123456789');
    (new Shared\Infrastructure\Http\ChunkedSapiEmitter())->emit(new Laminas\Diactoros\Response($part, 206, [
        'Content-Type' => 'video/mp4',
        'Content-Range' => 'bytes 10-19/100',
        'Content-Length' => '10',
    ]));

    return;
}

$response = new Presentation\Response\PrivateFileResponse(
    fopen((string) getenv('EMIT_FILE'), 'rb'),
    'Mon Espace_Chien été_2026-11-11.mp4',
    false,
);

memory_reset_peak_usage();
$before = memory_get_usage();
$emitter->emit($response);

file_put_contents(
    (string) getenv('EMIT_LOG'),
    json_encode(['emitter' => $_GET['emitter'] ?? 'chunked', 'used' => memory_get_peak_usage() - $before]) . "\n",
    FILE_APPEND,
);
