<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\AbstractAdminViewRequestHandler;

#[Path('/blog')]
abstract class BlogAdminView extends AbstractAdminViewRequestHandler
{
}
