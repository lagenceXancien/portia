<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Blog;

use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;

#[Middleware(ViewMiddleware::class)]
#[Path('/blog')]
abstract class BlogView extends AbstractRequestHandler
{
}
