<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum PostType: string
{
    case ARTICLE = 'article';
    case TUTORIAL = 'tutorial';
    case NEWS = 'news';
}
