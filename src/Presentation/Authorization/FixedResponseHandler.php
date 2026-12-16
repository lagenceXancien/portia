<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A handler that answers with a response made in advance, to run a middleware around it. */
final class FixedResponseHandler implements RequestHandlerInterface
{
    public function __construct(private ResponseInterface $response)
    {
    }

    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) the request is imposed by the PSR-15 interface */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->response;
    }
}
