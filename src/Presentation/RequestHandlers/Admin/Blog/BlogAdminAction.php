<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\AbstractAdminRequestHandler;

#[Path('/blog')]
abstract class BlogAdminAction extends AbstractAdminRequestHandler
{
}
